<?php

namespace Tests\Feature\Projects;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Goal;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_dashboard_displays_planned_date_without_an_actual_date(): void
    {
        $fixture = $this->projectDashboardFixture();
        $account = Account::where('project_id', $fixture['project']->id)->firstOrFail();
        $leaf = SubCategory::where('project_id', $fixture['project']->id)->where('name', 'Material')->firstOrFail();
        \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id, 'account_id' => $account->id,
            'sub_category_id' => $leaf->id, 'name' => 'Future dashboard item', 'type' => 'upcoming_expense',
            'status' => 'upcoming', 'amount' => '100', 'transaction_date' => null, 'due_date' => '2030-01-10']);
        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('recent_transactions.0.name', 'Future dashboard item')
                ->where('recent_transactions.0.display_date', '2030-01-10')
                ->where('recent_transactions.0.transaction_date', null));
    }

    public function test_dashboard_does_not_expose_transaction_details_without_transaction_permission(): void
    {
        $fixture = $this->projectDashboardFixture();
        Role::query()->where('name', 'project-dashboard-role')->firstOrFail()->revokePermissionTo('transactions.view');

        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code)
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('recent_transactions', 0));
    }

    public function test_dashboard_hides_account_balance_without_balance_permission(): void
    {
        $fixture = $this->projectDashboardFixture();
        Role::query()->where('name', 'project-dashboard-role')->firstOrFail()->revokePermissionTo('accounts.balance.view');

        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code)
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('summary.account_balance_total', null)
                ->where('summary_by_currency.VND.account_balance_total', null));
    }

    public function test_dashboard_and_budget_enforce_canonical_category_permission(): void
    {
        $fixture = $this->projectDashboardFixture();
        $transaction = Transaction::where('name', 'Project only expense')->firstOrFail();
        $allowed = SubCategory::findOrFail($transaction->sub_category_id);
        $denied = SubCategory::create([
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'project_id' => $fixture['project']->id,
            'category_id' => $allowed->category_id,
            'name' => 'Denied leaf',
        ]);
        Transaction::query()->whereKey($transaction->id)->update(['sub_category_id' => $denied->id]);

        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code)
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('summary.expense_total', '150.000')
                ->where('budgets.0.used', '150.000')
                ->has('recent_transactions', 2));
    }

    public function test_project_dashboard_separates_currencies_and_excludes_pending_from_totals(): void
    {
        $fixture = $this->projectDashboardFixture();
        $account = Account::query()->where('project_id', $fixture['project']->id)->firstOrFail();
        \Illuminate\Support\Facades\DB::table('accounts')->where('id', $account->id)->update(['currency' => 'VND']);
        $fixture['project']->financeScope->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usd = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id, 'finance_scope_id' => $fixture['project']->finance_scope_id, 'name' => 'USD Wallet', 'currency' => 'USD', 'opening_balance' => '20']);
        $projectSub = SubCategory::query()->where('project_id', $fixture['project']->id)->where('name', 'Material')->firstOrFail();
        $this->transaction($fixture['project'], $usd, 'USD expense', 'expense', '5.25', null, $projectSub);
        $pending = $this->transaction($fixture['project'], $usd, 'USD pending', 'expense', '10', null, $projectSub);
        $pending->status = 'pending_confirmation';
        \Tests\Support\LegacyCurrencyFixture::saveTransaction($pending);

        $this->actingAs($fixture['user'])->get("/projects/{$fixture['project']->code}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('summary.expense_total', null)
                ->where('summary_by_currency.VND.expense_total', '350.000')
                ->where('summary_by_currency.USD.expense_total', '5.250')
                ->where('summary_by_currency.USD.account_balance_total', '14.750')
                ->where('summary.transaction_count', 4)
                ->has('project_category_breakdown', 3)
                ->has('budgets', 1)
                ->where('budgets.0.progress_available', false));
    }

    public function test_project_budget_progress_excludes_pending_expenses(): void
    {
        $fixture = $this->projectDashboardFixture();
        $account = Account::query()->where('project_id', $fixture['project']->id)->firstOrFail();
        $projectSub = SubCategory::query()->where('project_id', $fixture['project']->id)->where('name', 'Material')->firstOrFail();
        $pending = $this->transaction($fixture['project'], $account, 'Pending budget expense', 'expense', '1000', null, $projectSub);
        $pending->update(['status' => 'pending_confirmation']);

        $this->actingAs($fixture['user'])->get("/projects/{$fixture['project']->code}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('budgets.0.used', '350.000')
                ->where('budgets.0.remaining', '150.000'));
    }

    public function test_project_budget_progress_preserves_large_integer_amounts(): void
    {
        $fixture = $this->projectDashboardFixture();
        $account = Account::query()->where('project_id', $fixture['project']->id)->firstOrFail();
        $projectSub = SubCategory::query()->where('project_id', $fixture['project']->id)->where('name', 'Material')->firstOrFail();
        Budget::query()->where('project_id', $fixture['project']->id)->update(['amount' => '9007199254740999']);
        $this->transaction($fixture['project'], $account, 'Large expense', 'expense', '9007199254740599', null, $projectSub);

        $this->actingAs($fixture['user'])->get("/projects/{$fixture['project']->code}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('budgets.0.used', '9007199254740949.000')
                ->where('budgets.0.remaining', '50.000'));
    }

    public function test_project_global_account_permission_does_not_include_another_users_personal_accounts(): void
    {
        $fixture = $this->projectDashboardFixture();
        Role::query()->where('name', 'project-dashboard-role')->firstOrFail()->givePermissionTo('accounts.global.use');
        $other = User::factory()->create();
        $scope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($other);
        $scope->update(['currency_code' => 'USD']);
        \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $other->id, 'finance_scope_id' => $scope->id, 'name' => 'Private USD', 'currency' => 'USD', 'opening_balance' => '100']);

        $this->actingAs($fixture['user'])->get("/projects/{$fixture['project']->code}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->missing('summary_by_currency.USD')
                ->where('summary.account_balance_total', '750.000'));
    }

    public function test_project_dashboard_excludes_parent_organization_accounts_even_if_legacy_permission_exists(): void
    {
        $fixture = $this->projectDashboardFixture();
        Role::query()->where('name', 'project-dashboard-role')->firstOrFail()->givePermissionTo('accounts.global.use');
        $organization = $fixture['project']->financeScope->parent;
        $organization->update(['currency_code' => 'USD']);
        \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $fixture['user']->id, 'finance_scope_id' => $organization->id,
            'name' => 'Organization-only USD', 'currency' => 'USD', 'opening_balance' => '100']);

        $this->actingAs($fixture['user'])->get("/projects/{$fixture['project']->code}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->missing('summary_by_currency.USD')
                ->where('summary.account_balance_total', '750.000'));
    }

    public function test_project_dashboard_shows_only_active_project_summary_and_local_breakdown(): void
    {
        $fixture = $this->projectDashboardFixture();

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Show')
                ->where('project.id', $fixture['project']->id)
                ->where('project.starts_at', '2026-07-01')
                ->where('project.ends_at', '2026-09-30')
                ->where('summary.income_total', '1000.000')
                ->where('summary.expense_total', '350.000')
                ->where('summary.balance', '650.000')
                ->where('summary.account_balance_total', '750.000')
                ->where('summary.transaction_count', 3)
                ->where('summary.budget_count', 1)
                ->where('summary.goal_count', 1)
                ->has('project_category_breakdown', 2)
                ->where('project_category_breakdown.0.label', 'Build / Material')
                ->where('project_category_breakdown.0.amount', '350.000')
                ->where('project_category_breakdown.1.label', 'Operations / Client Payment')
                ->where('project_category_breakdown.1.amount', '1000.000')
                ->missing('common_category_breakdown')
                ->has('recent_transactions', 3)
                ->where('recent_transactions.0.name', 'Project income')
                ->missing('recent_transactions.0.common_category')
                ->where('recent_transactions.1.name', 'Project common expense')
                ->where('recent_transactions.2.name', 'Project only expense')
                ->has('budgets', 1)
                ->where('budgets.0.used', '350.000')
                ->where('budgets.0.remaining', '150.000')
                ->where('budgets.0.project_sub_category.name', 'Material')
                ->missing('budgets.0.common_sub_category')
                ->has('goals', 1)
                ->where('goals.0.name', 'Project Goal')
                ->where('shortcuts.overview', "/projects/{$fixture['project']->code}")
                ->where('shortcuts.transactions', "/projects/{$fixture['project']->code}/transactions")
                ->where('shortcuts.accounts', "/projects/{$fixture['project']->code}/accounts")
                ->where('shortcuts.budgets', "/projects/{$fixture['project']->code}/budgets")
                ->where('shortcuts.goals', "/projects/{$fixture['project']->code}/goals")
                ->where('shortcuts.categories', "/projects/{$fixture['project']->code}/categories")
                ->where('shortcuts.members', "/projects/{$fixture['project']->code}/members")
                ->where('shortcuts.roles', "/projects/{$fixture['project']->code}/roles")
                ->where('shortcuts.reports', "/projects/{$fixture['project']->code}/reports"));
    }

    private function projectDashboardFixture(): array
    {
        $this->seed(PermissionSeeder::class);
        // Simulate an obsolete grant to verify it cannot cross scope boundaries.
        \App\Models\Permission::findOrCreate('accounts.global.use', 'web');

        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $owner->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
            'status' => 'active',
            'starts_at' => '2026-07-01',
            'ends_at' => '2026-09-30',
        ]);
        $otherProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $user = User::factory()->create();
        $role = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-dashboard-role',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo(['dashboard.view', 'transactions.view', 'accounts.view', 'accounts.balance.view', 'budgets.view', 'goals.view']);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        \App\Models\FinanceScopeMember::create([
            'finance_scope_id' => $project->finance_scope_id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);

        [, $incomeProject] = $this->categoryTree('Operations', 'Client Payment', 'income', $project);
        [, $projectSub] = $this->categoryTree('Build', 'Material', 'expense', $project);
        [, $otherProjectSub] = $this->categoryTree('Build', 'Other Material', 'expense', $otherProject);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $incomeProject->id],
            ['type' => 'sub_category', 'id' => $projectSub->id],
        ]);

        $account = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
            'currency' => 'VND',
            'opening_balance' => '100.000',
        ]);
        $otherAccount = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $user->id,
            'project_id' => $otherProject->id,
            'finance_scope_id' => $otherProject->finance_scope_id,
            'name' => 'Other Wallet',
            'opening_balance' => '0.000',
        ]);

        $this->transaction($project, $account, 'Project income', 'income', '1000.000', null, $incomeProject);
        $this->transaction($project, $account, 'Project common expense', 'expense', '150.000', null, $projectSub);
        $this->transaction($project, $account, 'Project only expense', 'expense', '200.000', null, $projectSub);
        $this->transaction($otherProject, $otherAccount, 'Other project expense', 'expense', '999.000', null, $otherProjectSub);
        Budget::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'sub_category_id' => $projectSub->id,
            'project_sub_category_id' => $projectSub->id,
            'period_start' => '2026-07-01',
            'amount' => '500.000',
            'scope_key' => Budget::scopeKeyFor($project->id, $projectSub->id),
        ]);
        Budget::create([
            'created_by_user_id' => $user->id,
            'project_id' => $otherProject->id,
            'finance_scope_id' => $otherProject->finance_scope_id,
            'sub_category_id' => $otherProjectSub->id,
            'project_sub_category_id' => $otherProjectSub->id,
            'period_start' => '2026-07-01',
            'amount' => '999.000',
            'scope_key' => Budget::scopeKeyFor($otherProject->id, $otherProjectSub->id),
        ]);
        Goal::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'name' => 'Project Goal',
            'target_amount' => '1000.000',
        ]);
        Goal::create([
            'created_by_user_id' => $user->id,
            'project_id' => $otherProject->id,
            'finance_scope_id' => $otherProject->finance_scope_id,
            'account_id' => $otherAccount->id,
            'name' => 'Other Goal',
            'target_amount' => '999.000',
        ]);

        return [
            'user' => $user,
            'project' => $project,
        ];
    }

    /**
     * @return array{Category, SubCategory}
     */
    private function categoryTree(string $categoryName, string $subCategoryName, string $type, ?Project $project = null): array
    {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'name' => $categoryName,
            'type' => $type,
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $category->finance_scope_id,
            'category_id' => $category->id,
            'name' => $subCategoryName,
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return [$category, $subCategory];
    }

    private function transaction(
        Project $project,
        Account $account,
        string $name,
        string $type,
        string $amount,
        ?SubCategory $commonSubCategory = null,
        ?SubCategory $projectSubCategory = null,
    ): Transaction {
        return \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $account->created_by_user_id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $commonSubCategory?->id ?? $projectSubCategory?->id,
            'global_sub_category_id' => $commonSubCategory?->id,
            'project_sub_category_id' => $projectSubCategory?->id,
            'type' => $type,
            'status' => 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => CarbonImmutable::parse('2026-07-10')->toDateString(),
        ]);
    }
}
