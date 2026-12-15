<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DefaultOrganizationReportAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_without_an_organization_context_is_rejected_without_creating_a_default_scope(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $before = \App\Models\FinanceScope::query()->count();

        foreach ([null, new \App\Models\FinanceScope(['type' => \App\Enums\FinanceScopeType::Personal])] as $invalidScope) {
            $request = \Illuminate\Http\Request::create('/reports/monthly');
            $request->setUserResolver(fn () => $user);
            $request->attributes->set('financeScope', $invalidScope);
            try {
                app(\App\Http\Controllers\ReportController::class)->monthly($request);
                $this->fail('A report without an Organization must be rejected.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
                $this->assertSame($before, \App\Models\FinanceScope::query()->count());
            }
        }
    }

    public function test_system_role_alone_cannot_open_organization_reports_or_export(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        app(DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => 0, 'name' => 'system-reporter', 'slug' => 'system-reporter', 'guard_name' => 'web']);
        $role->givePermissionTo(['projects.view', 'reports.view', 'reports.accounts.view', 'reports.monthly.view', 'reports.export',
            'accounts.view', 'accounts.create', 'categories.view', 'budgets.view', 'goals.view', 'calendar.view']);
        app(PermissionProvider::class)->runInSystem(fn () => $user->assignRole($role));

        foreach (['/reports', '/reports/accounts', '/reports/monthly', '/reports/export/monthly',
            '/accounts', '/categories', '/budgets', '/goals', '/calendar', '/calendar/events'] as $path) {
            $this->actingAs($user)->get($path)->assertNotFound();
        }
        foreach (['/organizations/default-organization/calendar', '/organizations/default-organization/calendar/events'] as $path) {
            $this->actingAs($user)->get($path)->assertForbidden();
        }
        $this->postJson('/organizations/default-organization/accounts', ['name' => 'Forbidden wallet', 'opening_balance' => '0', 'currency' => 'VND'])->assertForbidden();
        $this->assertDatabaseMissing('accounts', ['name' => 'Forbidden wallet']);
    }

    public function test_active_organization_member_needs_the_scoped_report_permission(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'org-reporter', 'slug' => 'org-reporter', 'guard_name' => 'web']);
        $role->givePermissionTo(['reports.accounts.view', 'accounts.view', 'accounts.create', 'categories.view', 'budgets.view', 'goals.view', 'calendar.view']);
        app(PermissionProvider::class)->assignRole($user, $organization, $role->id);
        $member = FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $organization->id,
            'name' => 'Scoped wallet', 'account_number' => 'SCOPED-001', 'opening_balance' => '0', 'currency' => 'VND']);

        $this->actingAs($user)->get('/organizations/default-organization/reports/accounts')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Reports/Accounts')->has('accounts', 1)
                ->where('accounts.0.name', 'Scoped wallet'));
        foreach (['/organizations/default-organization/accounts', '/organizations/default-organization/categories', '/organizations/default-organization/budgets', '/organizations/default-organization/goals', '/organizations/default-organization/calendar', '/organizations/default-organization/calendar/events'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->post('/organizations/default-organization/accounts', ['name' => 'Created scoped wallet', 'opening_balance' => '0', 'currency' => 'VND'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('accounts', ['name' => 'Created scoped wallet', 'finance_scope_id' => $organization->id]);
        $this->get('/organizations/default-organization/reports/monthly')->assertForbidden();
        $member->update(['status' => 'inactive']);
        $this->get('/organizations/default-organization/reports/accounts')->assertForbidden();
        $this->postJson('/organizations/default-organization/accounts', ['name' => 'Revoked wallet', 'opening_balance' => '0', 'currency' => 'VND'])->assertForbidden();
        $this->assertDatabaseMissing('accounts', ['name' => 'Revoked wallet']);
    }
}
