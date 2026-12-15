<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Models\Account;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\Scopes\WorkspaceEntryResolver;
use App\Services\Organizations\OrganizationLifecycleService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationAccountReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_report_amounts_reject_a_missing_context(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => 'Explicit scope', 'code' => 'ACCOUNT-EXPLICIT']);
        $account = Account::create(['finance_scope_id' => $organization->id, 'created_by_user_id' => $owner->id, 'name' => 'Account', 'currency' => 'VND', 'opening_balance' => '100']);
        $this->expectException(\InvalidArgumentException::class);
        $account->reportAmountsFor($owner, null, null);
    }

    public function test_balance_permission_is_checked_in_the_report_organization_even_when_another_scope_is_active(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $reader = User::factory()->create(['status' => 'active']);
        $scopes = app(OrganizationScopeService::class);
        $allowed = $scopes->create($owner, ['name' => 'Allowed balance', 'code' => 'BALANCE-ALLOWED']);
        $denied = $scopes->create($owner, ['name' => 'Denied balance', 'code' => 'BALANCE-DENIED']);
        $provider = app(PermissionProvider::class);
        foreach ([$allowed, $denied] as $scope) {
            $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'balance-reader-'.$scope->id, 'guard_name' => 'web']);
            if ($scope->id === $allowed->id) {
                $role->givePermissionTo('accounts.balance.view');
            }
            FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $reader->id, 'status' => 'active']);
            $provider->assignRole($reader, $scope, $role->id);
        }
        $accountAllowed = Account::create(['finance_scope_id' => $allowed->id, 'created_by_user_id' => $owner->id, 'name' => 'Allowed', 'currency' => 'VND', 'opening_balance' => '100']);
        $accountDenied = Account::create(['finance_scope_id' => $denied->id, 'created_by_user_id' => $owner->id, 'name' => 'Denied', 'currency' => 'VND', 'opening_balance' => '200']);

        $visible = $provider->runInScope($denied, fn () => $accountAllowed->reportAmountsFor($reader, null, null, FinanceContext::organization($allowed)));
        $hidden = $provider->runInScope($allowed, fn () => $accountDenied->reportAmountsFor($reader, null, null, FinanceContext::organization($denied)));

        $this->assertSame('100.000', $visible['current_balance'] ?? null);
        $this->assertArrayNotHasKey('current_balance', $hidden);
        $this->assertArrayNotHasKey('opening_balance', $hidden);
    }

    public function test_account_report_and_export_use_the_selected_organization(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scopes = app(OrganizationScopeService::class);
        $one = $scopes->create($owner, ['name' => 'Report one', 'code' => 'REPORT-ONE']);
        $two = $scopes->create($owner, ['name' => 'Report two', 'code' => 'REPORT-TWO']);
        foreach ([[$one, 'Wallet one'], [$two, 'Wallet two']] as [$scope, $name]) {
            Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id, 'name' => $name, 'currency' => 'VND', 'opening_balance' => '100']);
        }
        $base = '/organizations/REPORT-ONE';
        $this->actingAs($owner)->get($base.'/reports/accounts')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Accounts')->has('accounts', 1)->where('accounts.0.name', 'Wallet one')->where('accountBasePath', $base));
        $response = $this->get($base.'/reports/export/accounts')->assertOk()->streamedContent();
        $this->assertStringContainsString('Wallet one', $response);
        $this->assertStringNotContainsString('Wallet two', $response);
        $this->getJson($base.'/reports/accounts?date_from=2026-12-10&date_to=2026-12-01')->assertUnprocessable();
        $lifecycle = app(OrganizationLifecycleService::class);
        $lifecycle->update($owner, $one, $one->name, 'archived', $lifecycle->version($one));
        $this->get($base.'/reports/accounts')->assertOk()->assertInertia(fn (Assert $page) => $page->where('activeScope.writable', false)->has('accounts', 1));
        $this->get($base.'/reports/export/accounts')->assertOk();
    }

    public function test_system_admin_without_membership_cannot_read_account_report(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Private report', 'code' => 'PRIVATE-REPORT']);
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->actingAs($admin)->get('/organizations/'.$scope->code.'/reports/accounts')->assertNotFound();
    }

    public function test_report_reader_cannot_export_without_export_permission(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $reader = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Report reader', 'code' => 'REPORT-READER']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'account-report-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('reports.accounts.view');
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $reader->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($reader, $scope, $role->id);
        $base = '/organizations/REPORT-READER';
        $this->assertSame($base.'/reports/accounts', app(WorkspaceEntryResolver::class)->organization($reader, $scope));
        $this->actingAs($reader)->get($base.'/reports/accounts')->assertOk();
        $this->get($base.'/reports/export/accounts')->assertForbidden();
    }
}
