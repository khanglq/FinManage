<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\Scopes\WorkspaceEntryResolver;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NamedOrganizationAccountManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_organization_account_route_has_explicit_scope(): void
    {
        $viewer = User::factory()->create(['status' => 'active']);
        $this->authorizeDefaultOrganizationForTest($viewer, ['accounts.view']);
        $this->actingAs($viewer)->get('/organizations/default-organization/accounts')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Accounts/Index')->where('accountBasePath', '/organizations/default-organization'));
    }

    public function test_owner_can_manage_only_accounts_in_selected_organization(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $otherOwner = User::factory()->create(['status' => 'active']);
        $service = app(OrganizationScopeService::class);
        $organization = $service->create($owner, ['name' => 'Organization A', 'code' => 'accounts-a']);
        $other = $service->create($otherOwner, ['name' => 'Organization B', 'code' => 'accounts-b']);
        $account = Account::create(['finance_scope_id' => $organization->id, 'created_by_user_id' => $owner->id, 'name' => 'A wallet', 'currency' => 'VND', 'opening_balance' => 100]);
        $otherAccount = Account::create(['finance_scope_id' => $other->id, 'created_by_user_id' => $otherOwner->id, 'name' => 'B wallet', 'currency' => 'VND']);
        $base = '/organizations/'.$organization->code;

        $this->actingAs($owner)->get($base.'/accounts')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Accounts/Index')->has('accounts', 1)->where('accounts.0.name', 'A wallet')
            ->where('accountBasePath', $base));
        $this->get($base.'/accounts/'.$account->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Accounts/Show')->where('account.name', 'A wallet')->where('accountBasePath', $base));
        $this->post($base.'/accounts', ['name' => 'New A wallet', 'opening_balance' => '0', 'currency' => 'VND'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('accounts', ['finance_scope_id' => $organization->id, 'name' => 'New A wallet']);
        $this->get($base.'/accounts/'.$otherAccount->id)->assertNotFound();
        $this->putJson($base.'/accounts/'.$otherAccount->id, ['name' => 'Wrong wallet', 'opening_balance' => 0, 'currency' => 'VND'])->assertNotFound();
        $account->delete();
        $this->get($base.'/accounts/'.$account->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Accounts/Show')->where('account.name', 'A wallet'));
        $this->putJson($base.'/accounts/'.$account->id, ['name' => 'Archived edit', 'opening_balance' => 100, 'currency' => 'VND'])->assertNotFound();
        $this->deleteJson($base.'/accounts/'.$account->id)->assertNotFound();
        $otherAccount->delete();
        $this->get($base.'/accounts/'.$otherAccount->id)->assertNotFound();
    }

    public function test_viewer_without_balance_or_transaction_permission_cannot_see_balances_or_write(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $viewer = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => 'Organization', 'code' => 'accounts-limited']);
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'account-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('accounts.view');
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $viewer->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($viewer, $organization, $role->id);
        $account = Account::create(['finance_scope_id' => $organization->id, 'created_by_user_id' => $owner->id, 'name' => 'Restricted', 'currency' => 'VND', 'opening_balance' => 100]);
        $base = '/organizations/'.$organization->code;

        $this->assertSame($base.'/accounts', app(WorkspaceEntryResolver::class)->organization($viewer, $organization));
        $this->actingAs($viewer)->get($base.'/accounts')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('accounts', 1)->missing('accounts.0.opening_balance')->missing('accounts.0.current_balance'));
        $this->get($base.'/accounts/'.$account->id)->assertForbidden();
        $this->postJson($base.'/accounts', ['name' => 'Forbidden', 'opening_balance' => 0, 'currency' => 'VND'])->assertForbidden();
        $this->assertDatabaseMissing('accounts', ['name' => 'Forbidden']);
    }

    public function test_partial_category_access_shows_only_authorized_history_without_balance(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $viewer = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => 'Organization', 'code' => 'accounts-partial']);
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'partial-reader', 'guard_name' => 'web']);
        $role->givePermissionTo(['accounts.view', 'accounts.balance.view', 'accounts.update', 'transactions.view', 'reports.accounts.view', 'reports.export']);
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $viewer->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($viewer, $organization, $role->id);
        $account = Account::create(['finance_scope_id' => $organization->id, 'created_by_user_id' => $owner->id, 'name' => 'Scoped account', 'currency' => 'VND', 'opening_balance' => 1000]);
        foreach (['Visible' => 70, 'Hidden' => 30] as $name => $amount) {
            $category = Category::create(['finance_scope_id' => $organization->id, 'name' => $name, 'type' => 'expense']);
            $leaf = SubCategory::create(['finance_scope_id' => $organization->id, 'category_id' => $category->id, 'name' => $name]);
            if ($name === 'Visible') {
                RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
            }
            Transaction::create(['finance_scope_id' => $organization->id, 'created_by_user_id' => $owner->id,
                'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'name' => $name,
                'amount' => $amount, 'currency_snapshot' => 'VND', 'type' => 'expense', 'status' => 'settled', 'transaction_date' => '2026-12-05']);
        }
        $base = '/organizations/'.$organization->code;

        $this->actingAs($viewer)->get($base.'/accounts')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('accounts', 1)->missing('accounts.0.opening_balance')->missing('accounts.0.current_balance')
            ->where('accounts.0.visible_movement', '-70.000')->where('accounts.0.transactions_count', 1));
        $this->get($base.'/accounts/'.$account->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('items.data', 1)->where('items.data.0.name', 'Visible')
            ->missing('account.opening_balance')->missing('account.current_balance'));
        $this->get($base.'/reports/accounts')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('accounts', 1)->missing('accounts.0.opening_balance')->missing('accounts.0.current_balance')
            ->where('accounts.0.visible_movement', '-70.000'));
        $csv = $this->get($base.'/reports/export/accounts')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('opening_balance', $csv);
        $this->assertStringContainsString('-70.000', $csv);
        $this->putJson($base.'/accounts/'.$account->id, ['name' => 'Scoped account', 'opening_balance' => 900, 'currency' => 'VND'])->assertForbidden();
        $this->assertDatabaseHas('accounts', ['id' => $account->id, 'opening_balance' => 1000]);
    }
}
