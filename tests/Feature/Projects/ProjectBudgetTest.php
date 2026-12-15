<?php

namespace Tests\Feature\Projects;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_paused_project_budgets_remain_readable_but_reject_writes(): void
    {
        $fixture = $this->projectBudgetFixture(['budgets.view', 'budgets.create', 'budgets.update', 'budgets.delete']);
        $budget = $this->budget($fixture, null, $fixture['projectSub'], '1000');
        $fixture['project']->update(['status' => 'paused']);
        $fixture['project']->financeScope->update(['status' => 'paused']);
        $base = '/projects/'.$fixture['project']->code.'/budgets';
        $payload = ['sub_category_id' => $fixture['projectSub']->id, 'period_start' => '2027-08-01', 'amount' => '2000.000'];
        $this->actingAs($fixture['user'])->get($base)->assertOk();
        $this->post($base, $payload)->assertNotFound();
        $this->put($base.'/'.$budget->id, $payload)->assertNotFound();
        $this->delete($base.'/'.$budget->id)->assertNotFound();
        $this->assertDatabaseHas('budgets', ['id' => $budget->id, 'amount' => '1000', 'deleted_at' => null]);
    }

    public function test_budget_uniqueness_key_uses_canonical_local_category(): void
    {
        $fixture = $this->projectBudgetFixture(['budgets.view']);
        $budget = $this->budget($fixture, null, $fixture['projectSub'], '1000');
        $other = SubCategory::create([
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'project_id' => $fixture['project']->id,
            'category_id' => $fixture['projectSub']->category_id,
            'name' => 'Stale category',
        ]);
        Budget::query()->whereKey($budget->id)->update(['sub_category_id' => $other->id]);
        $budget->refresh();
        $budget->amount = '1100';
        $budget->save();
        $this->assertSame(Budget::scopeKeyFor($fixture['project']->id, $other->id), $budget->fresh()->scope_key);
    }

    public function test_old_category_dimension_does_not_expose_another_budget(): void
    {
        $fixture = $this->projectBudgetFixture(['budgets.view', 'budgets.update']);
        $budget = $this->budget($fixture, null, $fixture['projectSub'], '1000');
        $denied = SubCategory::create([
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'project_id' => $fixture['project']->id,
            'category_id' => $fixture['projectSub']->category_id,
            'name' => 'Denied budget leaf',
        ]);
        Budget::query()->whereKey($budget->id)->update(['sub_category_id' => $denied->id]);
        $url = '/projects/'.$fixture['project']->code.'/budgets';
        $this->actingAs($fixture['user'])->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('budgets', 0));
        $this->put($url.'/'.$budget->id, $this->payload($fixture, ['sub_category_id' => $fixture['projectSub']->id]))
            ->assertNotFound();
    }

    public function test_project_budget_creation_supplies_scope_without_model_inference(): void
    {
        $fixture = $this->projectBudgetFixture(['budgets.create']);
        Budget::withoutEvents(fn () => $this->actingAs($fixture['user'])
            ->post('/projects/'.$fixture['project']->code.'/budgets', $this->payload($fixture, [
                'global_sub_category_id' => null,
                'sub_category_id' => $fixture['projectSub']->id,
            ]))->assertSessionHasNoErrors());

        $this->assertDatabaseHas('budgets', ['finance_scope_id' => $fixture['project']->finance_scope_id,
            'sub_category_id' => $fixture['projectSub']->id]);
    }

    public function test_project_budget_rejects_organization_category_and_uses_local_category(): void
    {
        $fixture = $this->projectBudgetFixture(['budgets.create', 'budgets.view']);
        $url = "/projects/{$fixture['project']->code}/budgets";
        $payload = $this->payload($fixture, [
            'global_sub_category_id' => $fixture['commonSub']->id,
            'sub_category_id' => $fixture['projectSub']->id,
        ]);
        $this->actingAs($fixture['user'])->postJson($url, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('global_sub_category_id');
        $this->assertDatabaseMissing('budgets', ['project_id' => $fixture['project']->id]);
        $this->post($url, [...$payload, 'global_sub_category_id' => null])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('budgets', [
            'project_id' => $fixture['project']->id,
            'sub_category_id' => $fixture['projectSub']->id,
        ]);
    }

    public function test_inactive_project_budget_category_cannot_be_newly_assigned_but_existing_can_be_kept(): void
    {
        $fixture = $this->projectBudgetFixture(['budgets.view', 'budgets.create', 'budgets.update']);
        $budget = $this->budget($fixture, null, $fixture['projectSub'], '1000.000');
        $fixture['projectSub']->update(['is_active' => false]);
        $payload = $this->payload($fixture, ['sub_category_id' => $fixture['projectSub']->id]);
        $this->actingAs($fixture['user'])->post("/projects/{$fixture['project']->code}/budgets", [...$payload, 'period_start' => '2026-08-01'])->assertSessionHasErrors('sub_category_id');
        $this->put("/projects/{$fixture['project']->code}/budgets/{$budget->id}", $payload)->assertSessionHasNoErrors();
        $fixture['projectSub']->update(['is_active' => true]);
        $fixture['projectSub']->category->update(['is_active' => false]);
        $this->post("/projects/{$fixture['project']->code}/budgets", [...$payload, 'period_start' => '2026-08-01'])->assertSessionHasErrors('sub_category_id');
        $this->put("/projects/{$fixture['project']->code}/budgets/{$budget->id}", $payload)->assertSessionHasNoErrors();
    }

    public function test_deleted_project_dimension_retains_historical_usage_and_rejects_new_assignment(): void
    {
        $f = $this->projectBudgetFixture(['budgets.view', 'budgets.create', 'budgets.update']);
        $budget = $this->budget($f, null, $f['projectSub'], '1000');
        $f['projectSub']->delete();
        $url = "/projects/{$f['project']->code}/budgets";
        $payload = $this->payload($f, ['sub_category_id' => $f['projectSub']->id]);
        $this->actingAs($f['user'])->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('budgets.0.used', '300.000')->where('budgets.0.project_sub_category.name', $f['projectSub']->name));
        $this->put($url.'/'.$budget->id, [...$payload, 'amount' => '1100'])->assertSessionHasNoErrors();
        $this->assertSame('1100.000', $budget->fresh()->amount);
        $this->post($url, [...$payload, 'period_start' => '2027-01-01'])->assertSessionHasErrors('sub_category_id');
    }

    public function test_project_budget_stays_in_local_scope_when_parent_organization_changes(): void
    {
        $f = $this->projectBudgetFixture(['budgets.view', 'budgets.update']);
        $budget = $this->budget($f, null, $f['projectSub'], '1000');
        $organization = \App\Models\FinanceScope::create([
            'type' => 'organization', 'code' => 'PARENT-B', 'name' => 'Parent B', 'status' => 'active',
        ]);
        $f['project']->financeScope->update(['parent_scope_id' => $organization->id]);
        $url = "/projects/{$f['project']->code}/budgets";
        $this->actingAs($f['user'])->get($url)->assertInertia(fn (Assert $page) => $page->where('budgets.0.id', $budget->id));
        $this->put($url.'/'.$budget->id, $this->payload($f, ['sub_category_id' => $f['projectSub']->id]))
            ->assertSessionHasNoErrors();
    }

    public function test_project_budget_index_calculates_usage_for_local_category(): void
    {
        $fixture = $this->projectBudgetFixture(['budgets.view']);
        $this->budget($fixture, null, $fixture['projectSub'], '1000.000');

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/budgets")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Budgets')
                ->where('project.id', $fixture['project']->id)
                ->has('budgets', 1)
                ->where('budgets.0.amount', '1000.000')
                ->where('budgets.0.used', '300.000')
                ->missing('common_sub_categories')
                ->has('project_sub_categories', 1)
                ->where('project_sub_categories.0.id', $fixture['projectSub']->id));
    }

    public function test_project_budget_ignores_unsettled_expenses(): void
    {
        $fixture = $this->projectBudgetFixture(['budgets.view']);
        $this->budget($fixture, null, $fixture['projectSub'], '1000.000');
        Transaction::where('name', 'Project only')->update(['status' => 'pending_confirmation']);
        $account = Account::where('project_id', $fixture['project']->id)->firstOrFail();
        $lastDay = $this->transaction($fixture['project'], $account, 'Last day', '50.000', null, $fixture['projectSub']);
        $lastDay->update(['transaction_date' => '2026-07-31']);
        $this->actingAs($fixture['user'])->get("/projects/{$fixture['project']->code}/budgets")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('budgets.0.used', '150.000'));
    }

    public function test_project_budget_stores_currency_and_refuses_to_change_it(): void
    {
        $fixture = $this->projectBudgetFixture(['budgets.view', 'budgets.create', 'budgets.update']);
        $payload = $this->payload($fixture, ['sub_category_id' => $fixture['projectSub']->id, 'currency_snapshot' => 'USD']);
        $this->actingAs($fixture['user'])->post("/projects/{$fixture['project']->code}/budgets", $payload)->assertSessionHasNoErrors();
        $budget = Budget::where('project_id', $fixture['project']->id)->firstOrFail();
        $this->assertSame('USD', $budget->currency_snapshot);
        $this->put("/projects/{$fixture['project']->code}/budgets/{$budget->id}", [...$payload, 'currency_snapshot' => 'VND'])->assertSessionHasErrors('currency_snapshot');
        $this->assertSame('USD', $budget->fresh()->currency_snapshot);
    }

    public function test_project_budget_hides_progress_if_a_matching_expense_has_another_currency(): void
    {
        $fixture = $this->projectBudgetFixture(['budgets.view']);
        $this->budget($fixture, null, $fixture['projectSub'], '1000.000');
        $account = Account::create(['created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id, 'finance_scope_id' => $fixture['project']->finance_scope_id, 'name' => 'USD account', 'currency' => 'USD']);
        $this->transaction($fixture['project'], $account, 'USD expense', '10.250', null, $fixture['projectSub']);
        $this->actingAs($fixture['user'])->get("/projects/{$fixture['project']->code}/budgets")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('budgets.0.currency', 'VND')
                ->where('budgets.0.used', null)->where('budgets.0.remaining', null)->where('budgets.0.progress_available', false));
    }

    public function test_project_budget_mutations_validate_local_dimension_and_scope_key_uniqueness(): void
    {
        $fixture = $this->projectBudgetFixture([
            'budgets.create',
            'budgets.delete',
            'budgets.update',
            'budgets.view',
        ]);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/budgets", $this->payload($fixture, [
                'sub_category_id' => $fixture['projectSub']->id,
            ]))
            ->assertRedirect();

        $scopeKey = Budget::scopeKeyFor($fixture['project']->id, $fixture['projectSub']->id);
        $budget = Budget::where('scope_key', $scopeKey)->firstOrFail();
        $this->assertSame($fixture['project']->id, (int) $budget->project_id);
        $this->assertNull($budget->global_sub_category_id);
        $this->assertSame($fixture['projectSub']->id, (int) $budget->sub_category_id);
        $this->assertNull($budget->project_sub_category_id);
        $this->assertSame($scopeKey, $budget->scope_key);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/budgets", $this->payload($fixture, [
                'amount' => '2500.000',
                'sub_category_id' => $fixture['projectSub']->id,
            ]))
            ->assertSessionHasErrors('category');

        $this->assertSame(1, Budget::where('scope_key', $budget->scope_key)->count());
        $this->assertDatabaseHas('budgets', [
            'id' => $budget->id,
            'amount' => '1000.000',
        ]);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/budgets", $this->payload($fixture))
            ->assertSessionHasErrors('sub_category_id');

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/budgets", $this->payload($fixture, [
                'sub_category_id' => $fixture['otherProjectSub']->id,
            ]))
            ->assertSessionHasErrors('sub_category_id');

        $this->actingAs($fixture['user'])
            ->put("/projects/{$fixture['project']->code}/budgets/{$budget->id}", $this->payload($fixture, [
                'sub_category_id' => $fixture['projectSub']->id,
            ]))
            ->assertRedirect();

        $budget->refresh();
        $this->assertNull($budget->global_sub_category_id);
        $this->assertSame($fixture['projectSub']->id, (int) $budget->sub_category_id);
        $this->assertNull($budget->project_sub_category_id);

        $this->actingAs($fixture['user'])
            ->delete("/projects/{$fixture['project']->code}/budgets/{$budget->id}")
            ->assertRedirect();

        $this->assertSoftDeleted('budgets', ['id' => $budget->id]);
    }

    /**
     * @param  list<string>  $permissions
     * @return array<string, mixed>
     */
    private function projectBudgetFixture(array $permissions): array
    {
        $this->seed(PermissionSeeder::class);

        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $otherProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $user = User::factory()->create();
        $role = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-budget-role',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permissions);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);

        [, $commonSub] = $this->categoryTree('Common', null);
        [, $projectSub] = $this->categoryTree('Project', $project);
        [, $otherProjectSub] = $this->categoryTree('Other Project', $otherProject);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $commonSub->id],
            ['type' => 'sub_category', 'id' => $projectSub->id],
        ]);

        $account = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
            'currency' => 'VND',
            'opening_balance' => '0.000',
        ]);
        $otherAccount = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $otherProject->id,
            'finance_scope_id' => $otherProject->finance_scope_id,
            'name' => 'Other Wallet',
            'currency' => 'VND',
            'opening_balance' => '0.000',
        ]);

        $this->transaction($project, $account, 'Both dimensions', '100.000', null, $projectSub);
        $this->transaction($project, $account, 'Project only', '200.000', null, $projectSub);
        $this->transaction($project, $account, 'Common only', '300.000', $commonSub, null);
        $this->transaction($otherProject, $otherAccount, 'Other project', '400.000', null, $otherProjectSub);
        Transaction::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $commonSub->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $commonSub->id,
            'global_sub_category_id' => $commonSub->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Global only',
            'amount' => '500.000',
            'transaction_date' => '2026-07-10',
        ]);

        return [
            'user' => $user,
            'project' => $project,
            'commonSub' => $commonSub,
            'projectSub' => $projectSub,
            'otherProjectSub' => $otherProjectSub,
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $fixture, array $overrides = []): array
    {
        return [
            'global_sub_category_id' => null,
            'sub_category_id' => null,
            'period_start' => '2026-07-15',
            'amount' => '1000.000',
            'is_active' => true,
            ...$overrides,
        ];
    }

    /**
     * @return array{Category, SubCategory}
     */
    private function categoryTree(string $name, ?Project $project): array
    {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'name' => $name,
            'type' => 'expense',
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $category->finance_scope_id,
            'category_id' => $category->id,
            'name' => $name.' Sub',
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return [$category, $subCategory];
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function budget(
        array $fixture,
        ?SubCategory $commonSubCategory,
        ?SubCategory $projectSubCategory,
        string $amount,
    ): Budget {
        return Budget::create([
            'created_by_user_id' => $fixture['user']->id,
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'sub_category_id' => $commonSubCategory?->id ?? $projectSubCategory?->id,
            'global_sub_category_id' => $commonSubCategory?->id,
            'project_sub_category_id' => $projectSubCategory?->id,
            'scope_key' => Budget::scopeKeyFor(
                $fixture['project']->id,
                $commonSubCategory?->id ?? $projectSubCategory?->id,
            ),
            'period_start' => '2026-07-01',
            'amount' => $amount,
            'is_active' => true,
        ]);
    }

    private function transaction(
        Project $project,
        Account $account,
        string $name,
        string $amount,
        ?SubCategory $commonSubCategory = null,
        ?SubCategory $projectSubCategory = null,
    ): Transaction {
        return Transaction::create([
            'created_by_user_id' => $account->created_by_user_id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $commonSubCategory?->id ?? $projectSubCategory?->id,
            'global_sub_category_id' => $commonSubCategory?->id,
            'project_sub_category_id' => $projectSubCategory?->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => '2026-07-10',
        ]);
    }
}
