<?php

namespace Tests\Feature\Categories;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BudgetCategoryScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_budget_page_only_exposes_in_scope_budgets_and_subcategories(): void
    {
        [$user, $allowed, $blocked] = $this->fixture(['budgets.view']);
        Budget::create($this->budgetData($user, $allowed, '100.000'));
        Budget::create($this->budgetData($user, $blocked, '900.000'));

        $this->actingAs($user)
            ->get('/organizations/default-organization/budgets')
            ->assertInertia(fn (Assert $page) => $page
                ->has('budgets', 1)
                ->where('budgets.0.sub_category_id', $allowed->id)
                ->has('sub_categories', 1)
                ->where('sub_categories.0.id', $allowed->id)
                ->where('sub_categories.0.display_name', 'Food / Lunch')
                ->missing('categories'));
    }

    public function test_archiving_a_leaf_preserves_only_authorized_budget_history(): void
    {
        [$user, $allowed, $blocked] = $this->fixture(['budgets.view', 'budgets.update', 'budgets.create']);
        $budget = Budget::create($this->budgetData($user, $allowed, '100.000'));
        $other = Budget::create($this->budgetData($user, $blocked, '900.000'));
        $allowed->delete();
        $blocked->delete();

        $data = ['sub_category_id' => $allowed->id, 'period_start' => '2026-07-01', 'amount' => '120'];
        $this->actingAs($user)->get('/organizations/default-organization/budgets')->assertInertia(fn (Assert $page) => $page
            ->has('budgets', 1)->where('budgets.0.id', $budget->id)->where('budgets.0.sub_category.name', 'Lunch'));
        $this->put('/organizations/default-organization/budgets/'.$budget->id, $data)->assertSessionHasNoErrors();
        $this->assertSame('120.000', $budget->fresh()->amount);
        $this->post('/organizations/default-organization/budgets', [...$data, 'period_start' => '2026-08-01'])->assertSessionHasErrors('sub_category_id');
        $this->put('/organizations/default-organization/budgets/'.$other->id, $data)->assertNotFound();
    }

    public function test_budget_writes_reject_out_of_scope_subcategories(): void
    {
        [$user, $allowed, $blocked] = $this->fixture([
            'budgets.create',
            'budgets.update',
            'budgets.delete',
        ]);
        $allowedBudget = Budget::create($this->budgetData($user, $allowed, '100.000'));
        $blockedBudget = Budget::create($this->budgetData($user, $blocked, '900.000'));

        $this->actingAs($user)->post('/organizations/default-organization/budgets', [
            'sub_category_id' => $blocked->id,
            'period_start' => '2026-07-01',
            'amount' => '200.000',
        ])->assertSessionHasErrors('sub_category_id');

        $this->actingAs($user)->post('/organizations/default-organization/budgets', [
            'sub_category_id' => $allowed->id,
            'period_start' => '2026-08-01',
            'amount' => '300.000',
            'is_active' => true,
        ])->assertRedirect();
        $createdBudget = Budget::query()
            ->whereDate('period_start', '2026-08-01')
            ->where('scope_key', Budget::scopeKeyFor(null, $allowed->id))
            ->firstOrFail();
        $this->assertSame($allowed->id, (int) $createdBudget->sub_category_id);
        $this->assertNull($createdBudget->global_sub_category_id);
        $this->assertNull($createdBudget->project_sub_category_id);
        $this->assertSame('300.000', $createdBudget->amount);

        $this->actingAs($user)->put('/organizations/default-organization/budgets/'.$allowedBudget->id, [
            'sub_category_id' => $blocked->id,
            'period_start' => '2026-07-01',
            'amount' => '200.000',
        ])->assertSessionHasErrors('sub_category_id');

        $this->actingAs($user)->delete('/organizations/default-organization/budgets/'.$blockedBudget->id)->assertNotFound();
        $this->assertDatabaseHas('budgets', ['id' => $blockedBudget->id, 'deleted_at' => null]);
    }

    public function test_recreating_hidden_shared_budget_restores_existing_period_record(): void
    {
        [$user, $allowed] = $this->fixture([
            'budgets.create',
            'budgets.delete',
        ]);
        $period = '2026-07-01';
        $budget = Budget::create($this->budgetData($user, $allowed, '500.000'));

        $this->actingAs($user)->delete('/organizations/default-organization/budgets/'.$budget->id)->assertRedirect();
        $this->actingAs($user)->post('/organizations/default-organization/budgets', [
            'sub_category_id' => $allowed->id,
            'period_start' => $period,
            'amount' => '750.000',
            'is_active' => true,
        ])->assertRedirect();

        $this->assertSame(1, Budget::withTrashed()
            ->where('sub_category_id', $allowed->id)
            ->whereDate('period_start', $period)
            ->count());
        $this->assertDatabaseHas('budgets', [
            'id' => $budget->id,
            'amount' => '750.000',
            'deleted_at' => null,
        ]);
    }

    /**
     * @param  array<int, string>  $permissions
     * @return array{User, SubCategory, SubCategory}
     */
    private function fixture(array $permissions): array
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $allowed = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Lunch',
            'depth' => 1,
            'path' => '/1/',
        ]);
        $blocked = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Dinner',
            'depth' => 1,
            'path' => '/2/',
        ]);
        $role = Role::create([
            'finance_scope_id' => $organization->id,
            'name' => 'budget-scope-'.implode('-', $permissions),
            'guard_name' => 'web',
            'display_name' => 'Budget scope',
        ]);
        $role->givePermissionTo($permissions);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $allowed->id],
        ]);

        return [$user, $allowed, $blocked];
    }

    /**
     * @return array<string, mixed>
     */
    private function budgetData(User $user, SubCategory $subCategory, string $amount): array
    {
        return [
            'finance_scope_id' => $subCategory->finance_scope_id,
            'created_by_user_id' => $user->id,
            'sub_category_id' => $subCategory->id,
            'global_sub_category_id' => $subCategory->id,
            'project_sub_category_id' => null,
            'scope_key' => Budget::scopeKeyFor(null, $subCategory->id),
            'period_start' => '2026-07-01',
            'amount' => $amount,
            'is_active' => true,
        ];
    }
}
