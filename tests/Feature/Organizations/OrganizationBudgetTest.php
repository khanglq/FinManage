<?php

namespace Tests\Feature\Organizations;

use App\Models\Budget;
use App\Models\Account;
use App\Models\Category;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScopeMember;
use App\Services\Organizations\OrganizationLifecycleService;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\Scopes\WorkspaceEntryResolver;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_budget_rejects_stale_scope_settings(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Budget zone', 'code' => 'BUDGET-ZONE']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Leaf']);
        $role = Role::where('finance_scope_id', $scope->id)->where('name', 'organization-owner')->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $url = '/organizations/'.$scope->code.'/budgets';
        $data = ['sub_category_id' => $leaf->id, 'period_start' => '2026-12-01', 'amount' => '100', 'currency_snapshot' => 'VND'];
        $this->actingAs($owner)->post($url, $data)->assertSessionHasNoErrors();
        $budget = Budget::where('finance_scope_id', $scope->id)->firstOrFail();
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['settings_version' => 1]);
        $this->postJson($url, [...$data, 'period_start' => '2027-01-01', 'scope_settings_version' => 0])->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->putJson($url.'/'.$budget->id, [...$data, 'scope_settings_version' => 0])->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->put($url.'/'.$budget->id, [...$data, 'amount' => '150', 'scope_settings_version' => 1])->assertSessionHasNoErrors();
        $this->assertSame('150.000', $budget->fresh()->amount);
    }

    public function test_legacy_budget_url_is_not_available(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->authorizeDefaultOrganizationForTest($user, ['budgets.view', 'budgets.create']);
        $this->actingAs($user)->get('/budgets')->assertNotFound();
        $this->post('/budgets', [])->assertStatus(405);
    }

    public function test_budget_respects_scope_category_grants_and_archived_status(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $service = app(OrganizationScopeService::class);
        $one = $service->create($owner, ['name' => 'Budget one', 'code' => 'BUDGET-ORG-ONE']);
        $two = $service->create($owner, ['name' => 'Budget two', 'code' => 'BUDGET-ORG-TWO']);
        $category = Category::create(['finance_scope_id' => $one->id, 'name' => 'Expenses', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $one->id, 'category_id' => $category->id, 'name' => 'Supplies', 'is_active' => true]);
        $role = Role::where('finance_scope_id', $one->id)->where('name', 'organization-owner')->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $base = '/organizations/BUDGET-ORG-ONE/budgets';
        $payload = ['sub_category_id' => $leaf->id, 'period_start' => '2026-12-01', 'amount' => '100', 'currency_snapshot' => 'VND'];

        $this->actingAs($owner)->post($base, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $budget = Budget::where('finance_scope_id', $one->id)->firstOrFail();
        $this->postJson($base, $payload)->assertUnprocessable()->assertJsonValidationErrors('sub_category_id');
        $this->put($base.'/'.$budget->id, [...$payload, 'amount' => '150'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('150.000', $budget->fresh()->amount);
        $account = Account::create(['finance_scope_id' => $one->id, 'created_by_user_id' => $owner->id, 'name' => 'Cash', 'currency' => 'VND']);
        foreach ([['settled', '25'], ['pending', '40']] as [$status, $amount]) {
            Transaction::create(['finance_scope_id' => $one->id, 'created_by_user_id' => $owner->id, 'account_id' => $account->id,
                'sub_category_id' => $leaf->id, 'name' => 'Expense', 'amount' => $amount, 'type' => 'expense', 'status' => $status, 'transaction_date' => '2026-12-07']);
        }
        $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Budgets/Index')->has('budgets', 1)
            ->where('budgetBasePath', $base)->where('budgets.0.used', '25.000')->where('budgets.0.remaining', '125.000'));
        $this->get('/organizations/BUDGET-ORG-TWO/budgets')->assertOk()->assertInertia(fn (Assert $page) => $page->has('budgets', 0));
        $this->postJson('/organizations/BUDGET-ORG-TWO/budgets', $payload)->assertUnprocessable();
        $this->putJson('/organizations/BUDGET-ORG-TWO/budgets/'.$budget->id, $payload)->assertNotFound();
        $lifecycle = app(OrganizationLifecycleService::class);
        $lifecycle->update($owner, $one, $one->name, 'archived', $lifecycle->version($one));
        $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->where('activeScope.writable', false)->has('budgets', 1));
        $this->postJson($base, $payload)->assertNotFound();
        $this->assertSame('150.000', $budget->fresh()->amount);
    }

    public function test_reader_sees_only_budgets_for_granted_categories_and_cannot_write(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $reader = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Reader', 'code' => 'BUDGET-READER']);
        $readerRole = Role::create(['finance_scope_id' => $scope->id, 'name' => 'budget-reader', 'guard_name' => 'web']);
        $readerRole->givePermissionTo('budgets.view');
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $reader->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($reader, $scope, $readerRole->id);
        $this->assertSame('/organizations/BUDGET-READER/budgets', app(WorkspaceEntryResolver::class)->organization($reader, $scope));
        $ownerRole = Role::where('finance_scope_id', $scope->id)->where('name', 'organization-owner')->firstOrFail();
        foreach (['Visible', 'Hidden'] as $name) {
            $category = Category::create(['finance_scope_id' => $scope->id, 'name' => $name, 'type' => 'expense', 'is_active' => true]);
            $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => $name, 'is_active' => true]);
            RoleCategoryPermission::create(['role_id' => $ownerRole->id, 'category_id' => $category->id]);
            if ($name === 'Visible') RoleCategoryPermission::create(['role_id' => $readerRole->id, 'category_id' => $category->id]);
            $this->actingAs($owner)->post('/organizations/BUDGET-READER/budgets', ['sub_category_id' => $leaf->id,
                'period_start' => '2026-12-01', 'amount' => '100', 'currency_snapshot' => 'VND'])->assertSessionHasNoErrors();
        }
        $base = '/organizations/BUDGET-READER/budgets';
        $this->actingAs($reader)->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->has('budgets', 1)->where('budgets.0.sub_category.name', 'Visible'));
        $this->postJson($base, [])->assertForbidden();
    }
}
