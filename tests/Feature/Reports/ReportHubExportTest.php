<?php

namespace Tests\Feature\Reports;

use App\Models\Account;
use App\Models\Category;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ReportHubExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_transaction_report_and_csv_agree_after_both_timezone_changes(): void
    {
        [$user, $account, $incomeSub] = $this->reportDependencies();
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh', 'owner_user_id' => $user->id]);
        $transaction = \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'account_id' => $account->id, 'sub_category_id' => $incomeSub->id, 'type' => 'income',
            'status' => 'settled', 'name' => 'Timezone CSV boundary', 'amount' => '123', 'transaction_date' => '2026-12-17']);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $apply = app(\App\Services\Scopes\TimezoneChangeApplyOrganization::class);

        foreach (['America/Los_Angeles' => '2026-12-16', 'Asia/Ho_Chi_Minh' => '2026-12-17'] as $zone => $date) {
            $preview = $registry->create($scope->fresh(), $user, $zone);
            $apply->confirm($preview['preview_id'], $user, (string) \Illuminate\Support\Str::uuid());
            $query = '?date_from='.$date.'&date_to='.$date;
            $this->actingAs($user)->get('/organizations/default-organization/reports/transactions'.$query)->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->has('items.data', 1)
                    ->where('items.data.0.id', $transaction->id)->where('items.data.0.name', 'Timezone CSV boundary')
                    ->where('summary_by_currency.VND.income_total', '123.000'));
            $csv = $this->get('/organizations/default-organization/reports/export/transactions'.$query)->assertOk()->streamedContent();
            $this->assertStringContainsString('Timezone CSV boundary', $csv);
            $this->assertStringContainsString($date, $csv);
            $this->assertStringContainsString('123.000,VND,settled', $csv);
            $this->assertSame($date, $transaction->fresh()->transaction_date->toDateString());
        }
    }

    public function test_report_pages_and_exports_default_to_the_organization_local_year(): void
    {
        \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-31 17:30:00', 'UTC'));
        try {
            [$user, $account, $incomeSub] = $this->reportDependencies();
            $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
            $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
                'account_id' => $account->id, 'sub_category_id' => $incomeSub->id, 'type' => 'income',
                'status' => 'settled', 'name' => 'New local year', 'amount' => '123', 'transaction_date' => '2027-01-01']);
            foreach (['monthly', 'income-vs-expense'] as $report) {
                $this->actingAs($user)->get('/organizations/default-organization/reports/'.$report)->assertOk()
                    ->assertInertia(fn (AssertableInertia $page) => $page->where('year', 2027));
                $csv = $this->get('/organizations/default-organization/reports/export/'.$report)->assertOk()->streamedContent();
                $this->assertStringContainsString('123.000', $csv);
            }
        } finally {
            \Carbon\CarbonImmutable::setTestNow();
        }
    }

    public function test_report_hub_only_offers_rollup_with_its_explicit_permission(): void
    {
        $this->seed(PermissionSeeder::class);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'rollup-hub-reader', 'guard_name' => 'web']);
        $role->syncPermissions(['reports.view', 'projects.view', 'reports.categories.view']);
        $user = User::factory()->create();
        $this->assignScopedReporter($user, $role, $organization);
        $this->actingAs($user)->get('/organizations/default-organization/reports')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reports', 1)->where('reports.0.key', 'categories'));
        $role->givePermissionTo('reports.rollup.view');
        $this->get('/organizations/default-organization/reports')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reports', 2)->where('reports.1.key', 'organization-rollup'));
    }

    public function test_reports_hub_renders_legacy_allreports_parity(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $user = User::where('email', 'admin@example.test')->firstOrFail();
        $this->authorizeOrganizationReporter($user);

        $this->actingAs($user)
            ->get('/organizations/default-organization/reports')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Reports/Index')
                ->has('reports', 10)
                ->where('reports.8.key', 'categories')
                ->where('reports.8.permission', 'reports.categories.view')
                ->where('reports.9.key', 'organization-rollup')
                ->where('reports.9.permission', 'reports.rollup.view'));

        $this->actingAs($user)
            ->get('/reports/allreports')
            ->assertNotFound();
    }

    public function test_reports_hub_only_lists_reports_the_user_can_open(): void
    {
        $this->seed(PermissionSeeder::class);

        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create([
            'finance_scope_id' => $organization->id,
            'name' => 'monthly-report-reader',
            'guard_name' => 'web',
            'display_name' => 'Monthly report reader',
        ]);
        $role->syncPermissions(['reports.view', 'reports.monthly.view']);

        $user = User::factory()->create();
        $this->assignScopedReporter($user, $role, $organization);

        $this->actingAs($user)
            ->get('/organizations/default-organization/reports')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Reports/Index')
                ->has('reports', 1)
                ->where('reports.0.key', 'monthly')
                ->where('reports.0.title_key', 'reports_hub_monthly')
                ->where('reports.0.permission', 'reports.monthly.view'));
    }

    public function test_report_exports_require_permission_for_the_requested_report(): void
    {
        $this->seed(PermissionSeeder::class);

        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create([
            'finance_scope_id' => $organization->id,
            'name' => 'monthly-report-exporter',
            'guard_name' => 'web',
            'display_name' => 'Monthly report exporter',
        ]);
        $role->syncPermissions(['reports.view', 'reports.export', 'reports.monthly.view']);

        $user = User::factory()->create();
        $this->assignScopedReporter($user, $role, $organization);

        $this->actingAs($user)
            ->get('/organizations/default-organization/reports/export/accounts')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/organizations/default-organization/reports/export/monthly?year=2026&type=income')
            ->assertOk();
    }

    public function test_transaction_report_pages_use_i18n_title_and_report_keys(): void
    {
        $user = User::factory()->create();
        $this->authorizeOrganizationReporter($user);

        $this->actingAs($user)
            ->get('/organizations/default-organization/reports/income')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Reports/Transactions')
                ->where('title_key', 'reports_hub_income')
                ->where('report_key', 'income'));
    }

    public function test_filtered_export_includes_only_matching_history_with_its_currency_and_status(): void
    {
        [$user, $account, $leaf] = $this->reportDependencies('USD');
        foreach (['Pay July', 'Other July'] as $name) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'account_id' => $account->id,
                'sub_category_id' => $leaf->id, 'type' => 'income', 'status' => 'settled',
                'name' => $name, 'amount' => '12.25', 'transaction_date' => '2026-07-01']);
        }
        $leaf->delete();
        $this->actingAs($user)->get('/organizations/default-organization/reports/income?search=Pay')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('items.data', 1)->where('summary_by_currency.USD.income_total', '12.250'));
        $csv = $this->get('/organizations/default-organization/reports/export/income?search=Pay&type=expense')->assertOk()->streamedContent();
        $this->assertStringContainsString('Pay July', $csv);
        $this->assertStringNotContainsString('Other July', $csv);
        $this->assertStringContainsString('12.250,USD,settled', $csv);
    }

    public function test_missing_snapshot_does_not_inherit_account_currency_in_reports(): void
    {
        [$user, $account, $incomeSub] = $this->reportDependencies();
        $entry = \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'account_id' => $account->id,
            'sub_category_id' => $incomeSub->id, 'type' => 'income', 'status' => 'settled',
            'name' => 'Legacy', 'amount' => '12', 'transaction_date' => '2026-07-01']);
        Transaction::whereKey($entry->id)->update(['currency_snapshot' => null]);

        $this->actingAs($user)->get('/organizations/default-organization/reports/income')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('items.data.0.resolved_currency', 'UNKNOWN')->where('unknown_currency_count', 1)
            ->where('summary', null)->has('summary_by_currency', 0));
        $this->get('/organizations/default-organization/reports/accounts')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('accounts.0.currency', 'VND')->where('accounts.0.current_balance', null));
        $this->get('/organizations/default-organization/reports/export/monthly?year=2026')->assertStatus(422);
    }

    public function test_currency_filter_applies_to_report_and_export_from_historical_snapshot(): void
    {
        [$user, $vnd, $leaf] = $this->reportDependencies();
        $vnd->financeScope->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usd = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'USD wallet', 'opening_balance' => '0', 'currency' => 'USD']);
        foreach ([[$vnd, 'VND row'], [$usd, 'USD row']] as [$account, $name]) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'account_id' => $account->id,
                'sub_category_id' => $leaf->id, 'type' => 'income', 'status' => 'settled',
                'name' => $name, 'amount' => '12', 'transaction_date' => '2026-07-01']);
        }

        $this->actingAs($user)->get('/organizations/default-organization/reports/transactions?currency=USD')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('items.data', 1)->where('items.data.0.name', 'USD row')->where('filters.currency', 'USD'));
        $csv = $this->get('/organizations/default-organization/reports/export/transactions?currency=USD')->assertOk()->streamedContent();
        $this->assertStringContainsString('USD row', $csv);
        $this->assertStringNotContainsString('VND row', $csv);
        $this->assertStringContainsString('status,id', $csv);
    }

    public function test_partial_account_report_excludes_opening_and_closing_balances_from_screen_and_csv(): void
    {
        [$user, $account, $income, $expense] = $this->reportDependencies();
        $account->update(['opening_balance' => '55555']);
        $role = Role::query()->where('name', 'org-reporter-'.$user->id)->firstOrFail();
        app(\App\Services\Auth\RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $expense->id],
        ]);
        foreach ([[$income, 'income', '900'], [$expense, 'expense', '100']] as [$leaf, $type, $amount]) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'account_id' => $account->id,
                'sub_category_id' => $leaf->id, 'type' => $type, 'status' => 'settled',
                'name' => 'Movement', 'amount' => $amount, 'transaction_date' => '2026-07-01']);
        }
        $this->actingAs($user)->get('/organizations/default-organization/reports/accounts')->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('accounts.0.opening_balance')->missing('accounts.0.current_balance')
            ->where('accounts.0.visible_movement', '-100.000'));
        $csv = $this->get('/organizations/default-organization/reports/export/accounts')->assertOk()->streamedContent();
        $this->assertStringContainsString('VND,-100.000', $csv);
        $this->assertStringNotContainsString('55555', $csv);
        $this->assertStringNotContainsString('56355', $csv);
    }

    public function test_k02_full_ledger_access_still_requires_balance_permission_and_uses_the_selected_period(): void
    {
        [$user, $account, $income, $expense] = $this->reportDependencies();
        $account->update(['opening_balance' => '1000000']);
        foreach ([[$expense, 'expense', '100000', '2026-06-30'], [$expense, 'expense', '400000', '2026-07-31']] as [$leaf, $type, $amount, $date]) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'account_id' => $account->id,
                'sub_category_id' => $leaf->id, 'type' => $type, 'status' => 'settled',
                'name' => 'Expense', 'amount' => $amount, 'transaction_date' => $date]);
        }
        $filters = '?date_from=2026-07-01&date_to=2026-07-31';
        $this->actingAs($user)->get('/organizations/default-organization/reports/accounts'.$filters)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('accounts.0.opening_balance', '900000.000')->where('accounts.0.current_balance', '500000.000')
            ->where('accounts.0.visible_movement', '-400000.000')->where('filters.status', 'settled'));
        $this->assertStringContainsString('900000.000,500000.000,VND,-400000.000,2026-07-01,2026-07-31,settled',
            $this->get('/organizations/default-organization/reports/export/accounts'.$filters)->assertOk()->streamedContent());
        Role::query()->where('name', 'org-reporter-'.$user->id)->firstOrFail()->revokePermissionTo('accounts.balance.view');
        $user->unsetRelation('roles');
        $this->get('/organizations/default-organization/reports/accounts'.$filters)->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('accounts.0.opening_balance')->missing('accounts.0.current_balance')
            ->where('accounts.0.visible_movement', '-400000.000'));
        $csv = $this->get('/organizations/default-organization/reports/export/accounts'.$filters)->assertOk()->streamedContent();
        $this->assertStringNotContainsString('opening_balance', $csv);
        $this->assertStringNotContainsString('500000.000', $csv);
        $this->assertStringContainsString('VND,-400000.000,2026-07-01,2026-07-31,settled', $csv);
        $this->getJson('/organizations/default-organization/reports/export/accounts?date_from=2026-07-01&date_to=2026-06-30')->assertUnprocessable();
    }

    public function test_account_report_can_export_csv(): void
    {
        $user = User::factory()->create();
        \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'opening_balance' => '100.000']);
        $this->authorizeOrganizationReporter($user);

        $response = $this->actingAs($user)->get('/organizations/default-organization/reports/export/accounts');

        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('Wallet', $response->streamedContent());
    }

    public function test_income_vs_expense_and_monthly_reports_can_export_csv(): void
    {
        [$user, $account, $incomeSub, $expenseSub] = $this->reportDependencies();

        \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $incomeSub->id,
            'type' => 'income',
            'status' => 'settled',
            'name' => 'Salary',
            'amount' => '1000.000',
            'transaction_date' => '2026-07-10',
        ]);
        \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $expenseSub->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Lunch',
            'amount' => '100.000',
            'transaction_date' => '2026-07-11',
        ]);

        $yearly = $this->actingAs($user)->get('/organizations/default-organization/reports/export/income-vs-expense?year=2026');
        $yearly->assertOk();
        $this->assertStringContainsString('month,income,expense,balance', $yearly->streamedContent());

        $monthly = $this->actingAs($user)->get('/organizations/default-organization/reports/export/monthly?year=2026&type=income');
        $monthly->assertOk();
        $this->assertStringContainsString('type,category,1,2,3,4,5,6,7,8,9,10,11,12,total', $monthly->streamedContent());
        $this->assertStringContainsString('income,Income', $monthly->streamedContent());
    }

    public function test_monthly_reports_preserve_decimal_precision_for_large_amounts(): void
    {
        [$user, $account, $incomeSub] = $this->reportDependencies('USD');
        for ($i = 0; $i < 61; $i++) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'account_id' => $account->id,
                'sub_category_id' => $incomeSub->id, 'type' => 'income', 'status' => 'settled',
                'name' => 'Large income', 'amount' => '10000000000.01', 'transaction_date' => '2026-07-10']);
        }
        $this->actingAs($user)->get('/organizations/default-organization/reports/income-vs-expense?year=2026')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('months.6.income', '610000000000.610'));
        $this->get('/organizations/default-organization/reports/monthly?year=2026')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rows.0.total', '610000000000.610'));
        foreach (['monthly', 'income-vs-expense'] as $report) {
            $this->assertStringContainsString('610000000000.610', $this->get('/organizations/default-organization/reports/export/'.$report.'?year=2026')->assertOk()->streamedContent());
        }
    }

    public function test_monthly_reports_keep_currency_label_for_a_single_usd_currency(): void
    {
        [$user, $account, $incomeSub] = $this->reportDependencies('USD');
        \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'account_id' => $account->id,
            'sub_category_id' => $incomeSub->id, 'type' => 'income', 'status' => 'settled',
            'name' => 'Income', 'amount' => '10.25', 'transaction_date' => '2026-07-10']);
        foreach (['monthly', 'income-vs-expense'] as $report) {
            $this->actingAs($user)->get('/organizations/default-organization/reports/'.$report.'?year=2026')->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('currency_error', false)->where('currency', 'USD'));
            $csv = $this->get('/organizations/default-organization/reports/export/'.$report.'?year=2026')->assertOk()->streamedContent();
            $this->assertStringContainsString('currency', $csv);
            $this->assertStringContainsString('USD', $csv);
        }
    }

    public function test_monthly_reports_reject_mixed_currency_and_never_export_wrong_totals(): void
    {
        [$user, $account, $incomeSub] = $this->reportDependencies();
        $account->update(['currency' => 'VND']);
        $account->financeScope->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usd = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'USD wallet', 'currency' => 'USD']);
        foreach ([[$account, '100'], [$usd, '10.25']] as [$source, $amount]) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'account_id' => $source->id,
                'sub_category_id' => $incomeSub->id, 'type' => 'income', 'status' => 'settled',
                'name' => 'Income', 'amount' => $amount, 'transaction_date' => '2026-07-10']);
        }
        foreach (['monthly', 'income-vs-expense'] as $report) {
            $this->actingAs($user)->get('/organizations/default-organization/reports/'.$report.'?year=2026')->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('currency_error', true));
            $this->get('/organizations/default-organization/reports/export/'.$report.'?year=2026')->assertStatus(422);
        }
    }

    /**
     * @return array{User, Account, SubCategory, SubCategory}
     */
    private function reportDependencies(string $currency = 'VND'): array
    {
        $user = User::factory()->create();
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $scope->update(['currency_code' => $currency]);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'currency' => $currency, 'opening_balance' => '0.000']);
        $incomeCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Income', 'type' => 'income', 'is_active' => true]);
        $expenseCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $incomeSub = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $incomeCategory->id, 'name' => 'Salary', 'is_active' => true]);
        $expenseSub = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $expenseCategory->id, 'name' => 'Food', 'is_active' => true]);
        $this->authorizeOrganizationReporter($user);

        return [$user, $account, $incomeSub, $expenseSub];
    }

    private function authorizeOrganizationReporter(User $user): void
    {
        $this->seed(PermissionSeeder::class);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $name = 'org-reporter-'.$user->id;
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => $name, 'slug' => $name, 'guard_name' => 'web']);
        $role->givePermissionTo(\App\Models\Permission::query()->pluck('name')->all());
        $this->assignScopedReporter($user, $role, $organization);
        foreach (Category::query()->where('finance_scope_id', $organization->id)->get() as $category) {
            \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        }
    }

    private function assignScopedReporter(User $user, Role $role, \App\Models\FinanceScope $organization): void
    {
        \App\Models\FinanceScopeMember::query()->firstOrCreate([
            'finance_scope_id' => $organization->id, 'user_id' => $user->id,
        ], ['status' => 'active']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);
    }
}
