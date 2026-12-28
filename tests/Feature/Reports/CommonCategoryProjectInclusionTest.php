<?php

namespace Tests\Feature\Reports;

use App\Enums\TransactionType;
use App\Models\Account;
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

class CommonCategoryProjectInclusionTest extends TestCase
{
    use RefreshDatabase;

    public function test_common_category_report_defaults_to_global_plus_authorized_project_records(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($fixture['user'])
            ->get('/organizations/default-organization/reports/categories')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Categories')
                ->where('mode', 'all_common_classified')
                ->has('rows', 1)
                ->where('rows.0.category', 'Common Category')
                ->where('rows.0.sub_category', 'Common Sub')
                ->where('rows.0.income_total', '0.000')
                ->where('rows.0.expense_total', '600.000')
                ->where('rows.0.transactions_count', 3)
                ->where('rows.0.global_transactions_count', 1)
                ->where('rows.0.project_transactions_count', 2)
                ->where('rows.0.projects.0.name', 'Project A')
                ->where('totals.transactions_count', 3));
    }

    public function test_common_category_report_counts_only_settled_income_and_expense(): void
    {
        $fixture = $this->fixture();
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $fixture['user']->id, 'currency' => 'VND', 'name' => 'Report wallet', 'opening_balance' => '0']);
        foreach (['pending_confirmation', 'rejected'] as $status) {
            $item = $this->transaction($fixture['user'], $account, $status, '1000', TransactionType::Income->value, null, $fixture['commonSub']);
            $item->update(['status' => $status]);
        }
        $this->transaction($fixture['user'], $account, 'Upcoming', '1000', TransactionType::UpcomingIncome->value, null, $fixture['commonSub']);
        $projectAccount = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $fixture['project']->finance_scope_id, 'created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id, 'currency' => 'VND', 'name' => 'Project report wallet', 'opening_balance' => '0']);
        $pendingProject = $this->transaction($fixture['user'], $projectAccount, 'Project pending', '1000', TransactionType::Expense->value, $fixture['project'], null, $fixture['projectSub']);
        $pendingProject->update(['status' => 'pending_confirmation']);
        $this->transaction($fixture['user'], $projectAccount, 'Project upcoming', '1000', TransactionType::UpcomingExpense->value, $fixture['project'], null, $fixture['projectSub']);
        $this->actingAs($fixture['user'])->get('/organizations/default-organization/reports/categories')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('totals.income_total', '0.000')
                ->where('totals.expense_total', '600.000')
                ->where('totals.transactions_count', 3));
        $csv = $this->get('/organizations/default-organization/reports/export/categories')->assertOk()->streamedContent();
        $this->assertStringContainsString('600.000', $csv);
        $this->assertStringNotContainsString('2500.000', $csv);
    }

    public function test_common_category_report_never_adds_distinct_currencies_together(): void
    {
        $fixture = $this->fixture(includeDefaultTransactions: false);
        $vnd = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $fixture['user']->id, 'name' => 'VND wallet', 'currency' => 'VND']);
        $vnd->financeScope->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usd = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $fixture['user']->id, 'name' => 'USD wallet', 'currency' => 'USD']);
        $this->transaction($fixture['user'], $vnd, 'VND income', '100.000', TransactionType::Income->value, null, $fixture['commonSub']);
        $this->transaction($fixture['user'], $usd, 'USD income', '10.250', TransactionType::Income->value, null, $fixture['commonSub']);
        $this->actingAs($fixture['user'])->get('/organizations/default-organization/reports/categories?scope=global_only')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('rows', 2)->where('rows.0.currency', 'USD')->where('rows.0.income_total', '10.250')
                ->where('rows.1.currency', 'VND')->where('rows.1.income_total', '100.000')
                ->where('totals.income_total', null)->where('totals.transactions_count', 2)
                ->where('totals_by_currency.USD.income_total', '10.250')
                ->where('totals_by_currency.VND.income_total', '100.000'));
        $csv = $this->get('/organizations/default-organization/reports/export/categories?scope=global_only')->assertOk()->streamedContent();
        $this->assertStringContainsString('currency', $csv);
        $this->assertStringContainsString('USD', $csv);
        $this->assertStringContainsString('VND', $csv);
        $this->assertStringNotContainsString('110.250', $csv);
    }

    public function test_unknown_currencies_are_not_summed_together(): void
    {
        $fixture = $this->fixture(includeDefaultTransactions: false);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $fixture['user']->id, 'name' => 'Unknown snapshot wallet', 'currency' => 'VND']);
        $this->transaction($fixture['user'], $account, 'Unknown first', '20.000', TransactionType::Income->value, null, $fixture['commonSub']);
        $this->transaction($fixture['user'], $account, 'Unknown second', '30.000', TransactionType::Income->value, null, $fixture['commonSub']);
        Transaction::query()->where('account_id', $account->id)->update(['currency_snapshot' => null]);
        $this->actingAs($fixture['user'])->get('/organizations/default-organization/reports/categories?scope=global_only')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('rows', 2)->where('rows.0.currency', 'UNKNOWN')->where('rows.1.currency', 'UNKNOWN')
                ->where('totals_by_currency.UNKNOWN.income_total', null)->where('totals.income_total', null));
    }

    public function test_common_category_report_scope_modes_split_global_and_project_records(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($fixture['user'])
            ->get('/organizations/default-organization/reports/categories?scope=global_only')
            ->assertInertia(fn (Assert $page) => $page
                ->where('mode', 'global_only')
                ->where('rows.0.income_total', '0.000')
                ->where('rows.0.expense_total', '100.000')
                ->where('rows.0.transactions_count', 1)
                ->where('rows.0.project_transactions_count', 0));

        $this->actingAs($fixture['user'])
            ->get('/organizations/default-organization/reports/categories?scope=project_only')
            ->assertInertia(fn (Assert $page) => $page
                ->where('mode', 'project_only')
                ->where('rows.0.income_total', '0.000')
                ->where('rows.0.expense_total', '500.000')
                ->where('rows.0.transactions_count', 2)
                ->where('rows.0.global_transactions_count', 0)
                ->where('rows.0.projects.0.name', 'Project A'));
    }

    public function test_common_category_report_keeps_decimal_precision_for_large_amounts(): void
    {
        $fixture = $this->fixture(includeDefaultTransactions: false);
        app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate()->update(['currency_code' => 'USD']);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $fixture['user']->id, 'currency' => 'USD', 'name' => 'Large Wallet']);

        for ($i = 1; $i <= 61; $i++) {
            $this->transaction(
                $fixture['user'],
                $account,
                "Large common income {$i}",
                '10000000000.01',
                TransactionType::Income->value,
                null,
                $fixture['commonSub'],
            );
        }

        $this->actingAs($fixture['user'])
            ->get('/organizations/default-organization/reports/categories?scope=global_only')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.0.income_total', '610000000000.610')
                ->where('totals.income_total', '610000000000.610')
                ->where('totals.net_total', '610000000000.610'));
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(bool $includeDefaultTransactions = true): array
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $inaccessibleProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $projectWithoutReportPermission = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project C', 'code' => 'PROJECT-C']);

        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $globalRole = Role::create(['finance_scope_id' => $organization->id, 'name' => 'common-category-reporter', 'guard_name' => 'web']);
        $globalRole->givePermissionTo(['reports.categories.view', 'reports.view', 'reports.export', 'transactions.view']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $globalRole->id);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);

        [$commonCategory, $commonSub] = $this->categoryTree('Common Category');
        [, $projectSub] = $this->categoryTree('Project Category', $project);
        [, $blockedProjectSub] = $this->categoryTree('Blocked Project Category', $project);
        [, $inaccessibleProjectSub] = $this->categoryTree('Project B Category', $inaccessibleProject);
        [, $noReportProjectSub] = $this->categoryTree('Project C Category', $projectWithoutReportPermission);

        app(RolePermissionService::class)->syncCategoryScope($globalRole, [
            ['type' => 'sub_category', 'id' => $commonSub->id],
        ]);

        $projectRole = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-common-category-reporter',
            'guard_name' => 'web',
        ]);
        $projectRole->givePermissionTo(['reports.categories.view', 'transactions.view']);
        app(RolePermissionService::class)->syncCategoryScope($projectRole, [
            ['type' => 'sub_category', 'id' => $commonSub->id],
            ['type' => 'sub_category', 'id' => $projectSub->id],
        ]);
        $user->roles()->attach($projectRole->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
        app(\App\Services\Reports\CategoryMappingService::class)->createMapping($projectSub, $organization, $commonSub, $user);

        $noReportRole = Role::create([
            'project_id' => $projectWithoutReportPermission->id, 'finance_scope_id' => $projectWithoutReportPermission->finance_scope_id,
            'name' => 'project-no-report',
            'guard_name' => 'web',
        ]);
        $noReportRole->givePermissionTo('dashboard.view');
        app(RolePermissionService::class)->syncCategoryScope($noReportRole, [
            ['type' => 'sub_category', 'id' => $commonSub->id],
            ['type' => 'sub_category', 'id' => $noReportProjectSub->id],
        ]);
        $user->roles()->attach($noReportRole->id, [
            'project_id' => $projectWithoutReportPermission->id,
            'finance_scope_id' => $projectWithoutReportPermission->finance_scope_id,
        ]);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $projectWithoutReportPermission->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);

        $globalAccount = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $organization->id, 'created_by_user_id' => $user->id, 'currency' => 'VND', 'name' => 'Global Wallet']);
        $projectAccount = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $project->finance_scope_id, 'created_by_user_id' => $user->id, 'project_id' => $project->id, 'currency' => 'VND', 'name' => 'Project Wallet']);
        $inaccessibleAccount = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $inaccessibleProject->finance_scope_id, 'created_by_user_id' => $user->id, 'project_id' => $inaccessibleProject->id, 'currency' => 'VND', 'name' => 'Project B Wallet']);
        $noReportAccount = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $projectWithoutReportPermission->finance_scope_id, 'created_by_user_id' => $user->id, 'project_id' => $projectWithoutReportPermission->id, 'currency' => 'VND', 'name' => 'Project C Wallet']);

        if ($includeDefaultTransactions) {
            $this->transaction($user, $globalAccount, 'Organization expense', '100.000', TransactionType::Expense->value, null, $commonSub);
            $this->transaction($user, $projectAccount, 'Project mapped expense', '200.000', TransactionType::Expense->value, $project, null, $projectSub);
            $this->transaction($user, $projectAccount, 'Project dual expense', '300.000', TransactionType::Expense->value, $project, $commonSub, $projectSub);
            $this->transaction($user, $projectAccount, 'Project category outside grant', '400.000', TransactionType::Expense->value, $project, null, $blockedProjectSub);
            $this->transaction($user, $projectAccount, 'Project blocked dual expense', '900.000', TransactionType::Expense->value, $project, $commonSub, $blockedProjectSub);
            $this->transaction($user, $inaccessibleAccount, 'Inaccessible project expense', '500.000', TransactionType::Expense->value, $inaccessibleProject, $commonSub, $inaccessibleProjectSub);
            $this->transaction($user, $noReportAccount, 'No report permission expense', '700.000', TransactionType::Expense->value, $projectWithoutReportPermission, $commonSub, $noReportProjectSub);
        }

        return [
            'user' => $user,
            'project' => $project,
            'commonCategory' => $commonCategory,
            'commonSub' => $commonSub,
            'projectSub' => $projectSub,
        ];
    }

    /**
     * @return array{Category, SubCategory}
     */
    private function categoryTree(string $name, ?Project $project = null): array
    {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'name' => $name,
            'type' => 'expense',
            'is_active' => true,
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $category->finance_scope_id,
            'category_id' => $category->id,
            'name' => str_replace(' Category', '', $name).' Sub',
            'depth' => 1,
            'path' => '/pending/',
            'is_active' => true,
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return [$category, $subCategory];
    }

    private function transaction(
        User $user,
        Account $account,
        string $name,
        string $amount,
        string $type,
        ?Project $project,
        ?SubCategory $commonSubCategory,
        ?SubCategory $projectSubCategory = null,
    ): Transaction {
        return \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $user->id,
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? $account->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $project ? $projectSubCategory?->id : $commonSubCategory?->id,
            'global_sub_category_id' => $project ? null : $commonSubCategory?->id,
            'project_sub_category_id' => $projectSubCategory?->id,
            'type' => $type,
            'status' => str_contains($type, 'upcoming') ? 'upcoming' : 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => '2026-07-10',
        ]);
    }
}
