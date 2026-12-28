<?php

namespace Tests\Feature\Transactions;

use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Goal;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Queries\DashboardSummaryQuery;
use App\Queries\TransactionReportQuery;
use App\Services\Auth\RolePermissionService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GlobalTransactionRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_transaction_report_query_requires_an_explicit_finance_context(): void
    {
        $user = User::factory()->create();
        $before = \App\Models\FinanceScope::query()->count();
        try {
            app(TransactionReportQuery::class)->handle($user);
            $this->fail('A transaction report must require an explicit finance context.');
        } catch (\InvalidArgumentException) {
            $this->assertSame($before, \App\Models\FinanceScope::query()->count());
        }
    }

    public function test_global_transaction_query_excludes_project_transactions_with_common_category(): void
    {
        $fixture = $this->globalAndProjectFixture();

        $result = app(TransactionReportQuery::class)->handle($fixture['user'], context: \App\Finance\FinanceContext::organization($fixture['globalAccount']->finance_scope_id));

        $this->assertSame(['Global income'], $result['items']->getCollection()->pluck('name')->all());
        $this->assertSame('200.000', $result['summary']['income_total']);
    }

    public function test_global_transaction_summary_separates_currencies_and_excludes_unsettled_amounts(): void
    {
        $fixture = $this->globalAndProjectFixture();
        $fixture['globalAccount']->update(['currency' => 'VND']);
        $fixture['globalAccount']->financeScope->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usd = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $fixture['user']->id,
            'finance_scope_id' => $fixture['globalAccount']->finance_scope_id,
            'name' => 'Dollar wallet', 'currency' => 'USD', 'opening_balance' => '0', 'is_active' => true,
        ]);
        $this->transaction($fixture['user'], $usd, $fixture['subCategory'], 'USD income', '10.250');
        $pending = $this->transaction($fixture['user'], $usd, $fixture['subCategory'], 'USD pending', '100.000');
        $pending->status = 'pending_confirmation';
        \Tests\Support\LegacyCurrencyFixture::saveTransaction($pending);
        $result = app(TransactionReportQuery::class)->handle($fixture['user'], context: \App\Finance\FinanceContext::organization($fixture['globalAccount']->finance_scope_id));
        $this->assertNull($result['summary']);
        $this->assertSame('200.000', $result['summary_by_currency']['VND']['income_total']);
        $this->assertSame('10.250', $result['summary_by_currency']['USD']['income_total']);
        $this->assertSame(3, $result['items']->total());
        foreach (['/organizations/default-organization/transactions', '/organizations/default-organization/reports/transactions'] as $uri) {
            $this->actingAs($fixture['user'])->get($uri)->assertInertia(fn (Assert $page) => $page
                ->where('summary', null)
                ->where('summary_by_currency.USD.income_total', '10.250')
                ->where('summary_by_currency.VND.income_total', '200.000'));
        }
    }

    public function test_global_dashboard_excludes_project_owned_finance_records(): void
    {
        $fixture = $this->globalAndProjectFixture();

        $dashboard = app(DashboardSummaryQuery::class)->handle($fixture['user'], CarbonImmutable::parse('2026-07-10'), \App\Finance\FinanceContext::organization(app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id()));

        $this->assertSame('200.000', $dashboard['summary']['income_total']);
        $this->assertSame('300.000', $dashboard['summary']['account_balance_total']);
        $this->assertSame(['Global Wallet'], $dashboard['accounts']->pluck('name')->all());
        $this->assertSame(['Global income'], $dashboard['recent_transactions']->pluck('name')->all());
        $this->assertSame(['Global Goal'], $dashboard['goals']->pluck('name')->all());
    }

    public function test_global_operational_pages_exclude_project_owned_records(): void
    {
        $fixture = $this->globalAndProjectFixture();
        $user = $fixture['user'];

        $this->actingAs($user)
            ->get('/organizations/default-organization/accounts')
            ->assertInertia(fn (Assert $page) => $page
                ->has('accounts', 1)
                ->where('accounts.0.name', 'Global Wallet'));

        $this->actingAs($user)
            ->get('/organizations/default-organization/budgets')
            ->assertInertia(fn (Assert $page) => $page
                ->has('budgets', 1)
                ->where('budgets.0.id', $fixture['globalBudget']->id));

        $this->actingAs($user)
            ->get('/organizations/default-organization/goals')
            ->assertInertia(fn (Assert $page) => $page
                ->has('goals', 1)
                ->where('goals.0.name', 'Global Goal'));

        $this->actingAs($user)
            ->get('/organizations/default-organization/reports/accounts')
            ->assertInertia(fn (Assert $page) => $page
                ->has('accounts', 1)
                ->where('accounts.0.name', 'Global Wallet'));

        $this->actingAs($user)
            ->get('/organizations/default-organization/categories')
            ->assertInertia(fn (Assert $page) => $page
                ->has('categories', 1)
                ->where('categories.0.name', 'Common Category'));
    }

    public function test_global_calendar_and_reports_exclude_project_transactions(): void
    {
        $fixture = $this->globalAndProjectFixture();
        $user = $fixture['user'];

        $this->actingAs($user)
            ->get('/organizations/default-organization/calendar')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.title', 'Global income'));

        $this->actingAs($user)
            ->get('/organizations/default-organization/reports/income-vs-expense?year=2026')
            ->assertInertia(fn (Assert $page) => $page
                ->where('months.6.income', '200.000'));

        $this->actingAs($user)
            ->get('/organizations/default-organization/reports/monthly?year=2026&type=income')
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows', 1)
                ->where('rows.0.total', '200.000'));
    }

    public function test_global_monthly_and_income_expense_reports_exclude_pending_and_rejected(): void
    {
        $fixture = $this->globalAndProjectFixture();
        foreach (['pending_confirmation', 'rejected'] as $status) {
            $transaction = $this->transaction($fixture['user'], $fixture['globalAccount'], $fixture['subCategory'], 'Unsettled '.$status, '1000');
            $transaction->update(['status' => $status]);
        }
        $this->actingAs($fixture['user'])->get('/organizations/default-organization/reports/income-vs-expense?year=2026')
            ->assertInertia(fn (Assert $page) => $page->where('months.6.income', '200.000'));
        $this->get('/organizations/default-organization/reports/monthly?year=2026&type=income')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.total', '200.000')->where('rows.0.transactions_count', 1));
        $fixture['user']->givePermissionTo('reports.export');
        foreach (['income-vs-expense', 'monthly'] as $report) {
            $csv = $this->get("/organizations/default-organization/reports/export/{$report}?year=2026&type=income")->assertOk()->streamedContent();
            $this->assertStringNotContainsString('2200.000', $csv);
            $this->assertStringContainsString('200.000', $csv);
        }
    }

    public function test_global_create_maps_legacy_sub_category_to_common_category_dimension(): void
    {
        $fixture = $this->globalAndProjectFixture();
        $category = Category::create(['finance_scope_id' => $fixture['globalAccount']->finance_scope_id, 'name' => 'Expense Category', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $category->finance_scope_id, 'category_id' => $category->id, 'name' => 'Expense leaf', 'is_active' => true]);
        $role = Role::query()->where('name', 'organization-finance-reader')->firstOrFail();
        \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);

        $this->actingAs($fixture['user'])
            ->post('/organizations/default-organization/transactions', $this->transactionPayload($fixture, [
                'name' => 'Created global expense',
                'sub_category_id' => $leaf->id,
                'type' => TransactionType::Expense->value,
                'amount' => '125.000',
            ]))
            ->assertRedirect();

        $transaction = Transaction::where('name', 'Created global expense')->firstOrFail();

        $this->assertNull($transaction->project_id);
        $this->assertSame($leaf->id, (int) $transaction->sub_category_id);
        $this->assertNull($transaction->global_sub_category_id);
        $this->assertNull($transaction->project_sub_category_id);
    }

    public function test_global_update_maps_common_category_and_rejects_project_category_dimension(): void
    {
        $fixture = $this->globalAndProjectFixture();
        $transaction = $this->transaction(
            $fixture['user'],
            $fixture['globalAccount'],
            $fixture['subCategory'],
            'Editable global transaction',
            '80.000',
        );

        $this->actingAs($fixture['user'])
            ->put("/organizations/default-organization/transactions/{$transaction->id}", $this->transactionPayload($fixture, [
                'name' => 'Updated global transaction',
                'type' => TransactionType::Income->value,
                'amount' => '90.000',
            ]))
            ->assertRedirect();

        $transaction->refresh();

        $this->assertSame('Updated global transaction', $transaction->name);
        $this->assertSame($fixture['subCategory']->id, (int) $transaction->sub_category_id);
        $this->assertNull($transaction->global_sub_category_id);
        $this->assertNull($transaction->project_sub_category_id);

        $this->actingAs($fixture['user'])
            ->put("/organizations/default-organization/transactions/{$transaction->id}", $this->transactionPayload($fixture, [
                'name' => 'Should be rejected',
                'type' => TransactionType::Income->value,
                'project_sub_category_id' => $fixture['projectSubCategory']->id,
            ]))
            ->assertSessionHasErrors('project_sub_category_id');

        $this->assertSame('Updated global transaction', $transaction->fresh()->name);
    }

    public function test_global_pay_preserves_common_category_dimension(): void
    {
        $fixture = $this->globalAndProjectFixture();

        $this->actingAs($fixture['user'])
            ->post('/organizations/default-organization/transactions', $this->transactionPayload($fixture, [
                'name' => 'Upcoming global income',
                'type' => TransactionType::UpcomingIncome->value,
                'amount' => '300.000',
            ]))
            ->assertRedirect();

        $transaction = Transaction::where('name', 'Upcoming global income')->firstOrFail();

        $this->actingAs($fixture['user'])
            ->post("/organizations/default-organization/transactions/{$transaction->id}/pay")
            ->assertRedirect();

        $transaction->refresh();

        $this->assertSame(TransactionType::Income->value, $transaction->type);
        $this->assertSame('settled', $transaction->status);
        $this->assertSame($fixture['subCategory']->id, (int) $transaction->sub_category_id);
        $this->assertNull($transaction->global_sub_category_id);
        $this->assertNull($transaction->project_sub_category_id);
    }

    public function test_global_pay_does_not_settle_a_cancelled_upcoming_item(): void
    {
        $fixture = $this->globalAndProjectFixture();
        $transaction = $this->transaction($fixture['user'], $fixture['globalAccount'], $fixture['subCategory'], 'Cancelled upcoming', '50.000');
        $transaction->update(['type' => 'upcoming_expense', 'status' => 'cancelled']);

        $this->actingAs($fixture['user'])->post("/organizations/default-organization/transactions/{$transaction->id}/pay")
            ->assertSessionHasErrors('transaction');
        $this->assertSame('cancelled', $transaction->fresh()->status);
        $this->assertSame('upcoming_expense', $transaction->fresh()->type);
    }

    public function test_stale_global_payment_request_cannot_settle_an_item_twice(): void
    {
        $fixture = $this->globalAndProjectFixture();
        $transaction = $this->transaction($fixture['user'], $fixture['globalAccount'], $fixture['subCategory'], 'Concurrent upcoming', '50.000');
        $transaction->update(['type' => 'upcoming_expense', 'status' => 'upcoming']);
        $first = Transaction::findOrFail($transaction->id);
        $stale = Transaction::findOrFail($transaction->id);
        $pay = app(\App\Actions\Transactions\PayUpcomingTransaction::class);

        $organization = $first->financeScope;
        $settled = $pay->handle($fixture['user'], $organization, $first);
        $retry = $pay->handle($fixture['user'], $organization, $stale);
        $this->assertSame($settled->getKey(), $retry->getKey());
        $this->assertSame($settled->getRawOriginal('updated_at'), $retry->getRawOriginal('updated_at'));
        $this->assertSame('settled', $transaction->fresh()->status);
        $this->assertSame('expense', $transaction->fresh()->type);
    }

    public function test_global_cashbook_cannot_modify_or_void_an_operation_leg(): void
    {
        $fixture = $this->globalAndProjectFixture();
        $transaction = $this->transaction($fixture['user'], $fixture['globalAccount'], $fixture['subCategory'], 'Linked global leg', '50.000');
        $operation = \Illuminate\Support\Facades\DB::table('finance_operations')->insertGetId([
            'type' => 'team_contribution', 'status' => 'confirmed',
            'initiated_by_user_id' => $fixture['user']->id, 'occurred_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_operation_transactions')->insert([
            'finance_operation_id' => $operation, 'transaction_id' => $transaction->id, 'role' => 'team_inflow',
        ]);

        $this->actingAs($fixture['user'])->put("/organizations/default-organization/transactions/{$transaction->id}", $this->transactionPayload($fixture, ['amount' => '200.000']))
            ->assertSessionHasErrors('transaction');
        $this->delete("/organizations/default-organization/transactions/{$transaction->id}")->assertSessionHasErrors('transaction');
        $this->assertSame('50.000', $transaction->fresh()->amount);
        $this->assertNotSoftDeleted('transactions', ['id' => $transaction->id]);
    }

    public function test_global_transaction_routes_do_not_mutate_project_transactions(): void
    {
        $fixture = $this->globalAndProjectFixture();
        $projectRole = Role::create([
            'project_id' => $fixture['project']->id, 'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'project-transaction-editor',
            'guard_name' => 'web',
        ]);
        $projectRole->givePermissionTo(['transactions.delete', 'transactions.pay', 'transactions.update']);
        app(RolePermissionService::class)->syncCategoryScope($projectRole, [
            ['type' => 'sub_category', 'id' => $fixture['subCategory']->id],
        ]);
        $fixture['user']->roles()->attach($projectRole->id, [
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
        ]);
        $projectTransaction = Transaction::where('name', 'Project income')->firstOrFail();

        $this->actingAs($fixture['user'])
            ->put("/organizations/default-organization/transactions/{$projectTransaction->id}", $this->transactionPayload($fixture, [
                'name' => 'Should not become global',
            ]))
            ->assertNotFound();

        $this->actingAs($fixture['user'])
            ->delete("/organizations/default-organization/transactions/{$projectTransaction->id}")
            ->assertNotFound();

        $upcomingProjectTransaction = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $fixture['user']->id,
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'account_id' => $projectTransaction->account_id,
            'sub_category_id' => $fixture['subCategory']->id,
            'global_sub_category_id' => $fixture['subCategory']->id,
            'type' => TransactionType::UpcomingExpense->value,
            'status' => 'upcoming',
            'name' => 'Upcoming project expense',
            'amount' => '50.000',
            'transaction_date' => '2026-07-11',
        ]);

        $this->actingAs($fixture['user'])
            ->post("/organizations/default-organization/transactions/{$upcomingProjectTransaction->id}/pay")
            ->assertNotFound();

        $this->assertSame('Project income', $projectTransaction->fresh()->name);
        $this->assertSame(TransactionType::UpcomingExpense->value, $upcomingProjectTransaction->fresh()->type);
    }

    /**
     * @return array<string, mixed>
     */
    private function globalAndProjectFixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ]);
        $role = Role::create(['name' => 'global-finance-reader', 'guard_name' => 'web']);
        $role->givePermissionTo([
            'accounts.view',
            'accounts.balance.view',
            'budgets.view',
            'calendar.view',
            'categories.view',
            'dashboard.view',
            'goals.view',
            'reports.accounts.view',
            'reports.income-vs-expense.view',
            'reports.monthly.view',
            'reports.transactions.view',
            'reports.view',
            'transactions.create',
            'transactions.delete',
            'transactions.pay',
            'transactions.update',
            'transactions.view',
        ]);
        $user->assignRole($role);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $scopedRole = Role::create(['finance_scope_id' => $organization->id, 'name' => 'organization-finance-reader', 'slug' => 'organization-finance-reader', 'guard_name' => 'web']);
        $scopedRole->givePermissionTo([...$role->permissions()->pluck('name')->all(), 'accounts.balance.view', 'reports.export']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $scopedRole->id);
        [$category, $subCategory] = $this->categoryTree('Common Category');
        [, $projectSubCategory] = $this->categoryTree('Project Category', $project);
        app(RolePermissionService::class)->syncCategoryScope($scopedRole, [
            ['type' => 'sub_category', 'id' => $subCategory->id],
        ]);

        $globalAccount = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $organization->id,
            'name' => 'Global Wallet',
            'opening_balance' => '100.000',
            'is_active' => true,
        ]);
        $projectAccount = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
            'opening_balance' => '999.000',
            'is_active' => true,
        ]);
        $this->transaction($user, $globalAccount, $subCategory, 'Global income', '200.000');
        $this->transaction($user, $projectAccount, $subCategory, 'Project income', '900.000', $project);

        $globalBudget = Budget::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $organization->id,
            'sub_category_id' => $subCategory->id,
            'global_sub_category_id' => $subCategory->id,
            'period_start' => '2026-07-01',
            'amount' => '500.000',
            'is_active' => true,
        ]);
        Budget::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'sub_category_id' => $subCategory->id,
            'global_sub_category_id' => $subCategory->id,
            'period_start' => '2026-08-01',
            'amount' => '700.000',
            'is_active' => true,
        ]);
        Goal::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $organization->id,
            'name' => 'Global Goal',
            'opening_amount' => '10.000',
            'target_amount' => '100.000',
            'deposit_amount' => '0.000',
            'status' => 'active',
        ]);
        Goal::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Goal',
            'opening_amount' => '20.000',
            'target_amount' => '200.000',
            'deposit_amount' => '0.000',
            'status' => 'active',
        ]);

        return [
            'user' => $user,
            'project' => $project,
            'category' => $category,
            'subCategory' => $subCategory,
            'projectSubCategory' => $projectSubCategory,
            'globalAccount' => $globalAccount,
            'globalBudget' => $globalBudget,
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function transactionPayload(array $fixture, array $overrides = []): array
    {
        return [
            'account_id' => $fixture['globalAccount']->id,
            'sub_category_id' => $fixture['subCategory']->id,
            'type' => TransactionType::Expense->value,
            'name' => 'Global transaction payload',
            'amount' => '100.000',
            'transaction_date' => '2026-07-10',
            'due_date' => null,
            'reference' => null,
            'description' => null,
            ...$overrides,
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
            'type' => 'income',
            'is_active' => true,
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $category->finance_scope_id,
            'category_id' => $category->id,
            'name' => $name.' Sub',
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
        SubCategory $subCategory,
        string $name,
        string $amount,
        ?Project $project = null,
    ): Transaction {
        return \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $user->id,
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? $account->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => TransactionType::Income->value,
            'status' => 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => '2026-07-10',
        ]);
    }
}
