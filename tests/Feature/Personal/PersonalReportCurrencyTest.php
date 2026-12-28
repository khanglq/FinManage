<?php

namespace Tests\Feature\Personal;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonalReportCurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_report_exports_stop_if_the_owner_is_disabled_before_streaming(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $this->actingAs($user);
        $responses = [];
        foreach (['/personal/finance/reports/export', '/personal/finance/reports/transactions/all/export',
            '/personal/finance/reports/accounts/export', '/personal/finance/reports/budgets/export'] as $url) {
            $responses[] = $this->get($url)->assertOk();
        }
        $user->update(['status' => 'inactive']);
        foreach ($responses as $response) {
            $level = ob_get_level();
            try {
                $response->streamedContent();
                $this->fail('Disabled owner must not receive report output.');
            } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
                $this->assertSame(403, $exception->getInnerException()->getStatusCode());
                $this->assertSame('', ob_get_contents());
            } finally {
                while (ob_get_level() > $level) ob_end_clean();
            }
        }
    }

    public function test_personal_report_export_stops_if_scope_owner_changes_before_streaming(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $response = $this->actingAs($user)->get('/personal/finance/reports/accounts/export')->assertOk();
        $scope->update(['owner_user_id' => $other->id]);
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('A different scope owner must prevent report output.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    public function test_personal_budget_report_reuses_progress_and_marks_unknown_or_exceeded(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['currency_code' => 'VND']);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Budget account', 'currency' => 'VND', 'opening_balance' => '0']);
        $category = Category::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Budget category', 'type' => 'expense']);
        $sub = SubCategory::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Budget leaf']);
        Budget::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'sub_category_id' => $sub->id,
            'period_start' => '2026-01-01', 'amount' => '50', 'currency_snapshot' => 'VND', 'is_active' => true]);
        Budget::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'sub_category_id' => $sub->id,
            'period_start' => '2026-02-01', 'amount' => '100', 'currency_snapshot' => 'VND', 'is_active' => false]);
        $actual = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id,
            'sub_category_id' => $sub->id, 'name' => 'Budget expense', 'type' => 'expense', 'status' => 'settled',
            'amount' => '70', 'transaction_date' => '2026-01-20']);
        Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id,
            'sub_category_id' => $sub->id, 'name' => 'Planned expense', 'type' => 'upcoming_expense', 'status' => 'upcoming',
            'amount' => '30', 'due_date' => '2026-01-21']);
        $url = '/personal/finance/reports/budgets?period=2026-01';
        $this->actingAs($user)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Personal/BudgetReport')
            ->has('rows', 1)->where('rows.0.amount', '50.000')->where('rows.0.used', '70.000')
            ->where('rows.0.remaining', '0.000')->where('rows.0.over_budget', '20.000'));
        $this->get('/personal/finance/reports/budgets')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('rows', 2)->where('rows.0.is_active', false)->where('rows.1.is_active', true));
        $csv = $this->get('/personal/finance/reports/budgets/export?period=2026-01')->assertOk()->streamedContent();
        $this->assertStringContainsString('70.000', $csv);
        $this->assertStringContainsString('20.000', $csv);
        $this->assertStringNotContainsString('100.000', $csv);
        \Illuminate\Support\Facades\DB::table('transactions')->where('id', $actual->id)->update(['currency_snapshot' => null]);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.0.progress_available', false)
            ->where('rows.0.used', null)->where('rows.0.over_budget', null)->where('rows.0.progress_issue', 'missing_snapshot'));
        $unknownCsv = $this->get('/personal/finance/reports/budgets/export?period=2026-01')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('70.000', $unknownCsv);
        \Illuminate\Support\Facades\DB::table('transactions')->where('id', $actual->id)->update(['currency_snapshot' => 'USD']);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.0.progress_available', false)
            ->where('rows.0.progress_issue', 'currency_mismatch')->where('rows.0.over_budget', null));
        $this->get('/personal/finance/reports/budgets?period=invalid')->assertSessionHasErrors('period');
    }

    public function test_personal_account_report_groups_period_movements_without_mixing_planned(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['currency_code' => 'VND']);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Account A', 'currency' => 'VND', 'opening_balance' => '1000']);
        $empty = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Account B', 'currency' => 'VND', 'opening_balance' => '0']);
        $category = Category::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Report', 'type' => 'expense']);
        $sub = SubCategory::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Leaf']);
        foreach ([['income', 'settled', '40', '2026-01-10', null], ['expense', 'settled', '20', '2026-01-11', null],
            ['upcoming_expense', 'upcoming', '7', null, '2026-01-12'], ['expense', 'settled', '90', '2026-02-01', null]] as [$type, $status, $amount, $date, $due]) {
            Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id,
                'sub_category_id' => $sub->id, 'name' => 'Account report '.$amount, 'type' => $type, 'status' => $status,
                'amount' => $amount, 'transaction_date' => $date, 'due_date' => $due]);
        }
        $url = '/personal/finance/reports/accounts?date_from=2026-01-01&date_to=2026-01-31';
        $this->actingAs($user)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Personal/AccountReport')->has('rows', 2)->where('rows.0.name', 'Account A')
            ->where('rows.0.income_total', '40.000')->where('rows.0.expense_total', '20.000')
            ->where('rows.0.net_total', '20.000')->where('rows.0.upcoming_expense_total', '7.000')
            ->where('rows.1.id', $empty->id)->where('rows.1.net_total', '0.000'));
        $csv = $this->get('/personal/finance/reports/accounts/export?date_from=2026-01-01&date_to=2026-01-31')->assertOk()->streamedContent();
        $this->assertStringContainsString('Account A', $csv);
        $this->assertStringContainsString('20.000', $csv);
        $this->assertStringNotContainsString('90.000', $csv);
        $this->assertStringNotContainsString('1000.000', $csv);
        $unknown = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id,
            'sub_category_id' => $sub->id, 'name' => 'Unknown account currency', 'type' => 'expense', 'status' => 'settled',
            'amount' => '9', 'transaction_date' => '2026-01-15']);
        \Illuminate\Support\Facades\DB::table('transactions')->where('id', $unknown->id)->update(['currency_snapshot' => null]);
        $account->delete();
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->has('rows', 3)
            ->where('rows.0.currency', 'UNKNOWN')->where('rows.0.expense_total', null)->where('rows.0.archived', true)
            ->where('rows.1.currency', 'VND')->where('rows.1.net_total', '20.000'));
    }

    public function test_specialized_transaction_reports_filter_exact_types_and_export_the_same_rows(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['currency_code' => 'VND']);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Report account', 'currency' => 'VND', 'opening_balance' => '0']);
        $category = Category::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Report', 'type' => 'expense']);
        $sub = SubCategory::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Report leaf']);
        foreach ([['income', 'settled', 'Real income'], ['expense', 'settled', 'Real expense'],
            ['upcoming_income', 'upcoming', 'Planned income'], ['upcoming_expense', 'pending', 'Planned expense']] as [$type, $status, $name]) {
            Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                'account_id' => $account->id, 'sub_category_id' => $sub->id, 'name' => $name, 'type' => $type, 'status' => $status,
                'amount' => '10', 'transaction_date' => str_starts_with($type, 'upcoming') ? null : '2026-01-10',
                'due_date' => str_starts_with($type, 'upcoming') ? '2026-01-15' : null]);
        }
        $this->actingAs($user)->get('/personal/finance/reports/hub')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/ReportHub'));
        foreach (['income' => 'Real income', 'expense' => 'Real expense',
            'upcoming-income' => 'Planned income', 'upcoming-expense' => 'Planned expense'] as $key => $name) {
            $this->get('/personal/finance/reports/transactions/'.$key.'?date_from=2026-01-01&date_to=2026-01-31')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('Personal/TransactionReport')
                    ->where('report_key', $key)->has('items', 1)->where('items.0.name', $name)
                    ->where('summary_by_currency.VND.'.str_replace('-', '_', $key).'_total', '10.000'));
            $csv = $this->get('/personal/finance/reports/transactions/'.$key.'/export?date_from=2026-01-01&date_to=2026-01-31')->assertOk()->streamedContent();
            $this->assertStringContainsString($name, $csv);
            foreach (['Real income', 'Real expense', 'Planned income', 'Planned expense'] as $other) {
                if ($other !== $name) $this->assertStringNotContainsString($other, $csv);
            }
        }
        $this->get('/personal/finance/reports/transactions/all')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('items', 4));
        $this->get('/personal/finance/reports/transactions/all?date_from=2026-02-01')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('items', 0));
        $other = User::factory()->create();
        $otherScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($other);
        $otherAccount = Account::create(['created_by_user_id' => $other->id, 'finance_scope_id' => $otherScope->id,
            'name' => 'Other account', 'currency' => $otherScope->currency_code, 'opening_balance' => '0']);
        $otherCategory = Category::create(['created_by_user_id' => $other->id, 'finance_scope_id' => $otherScope->id, 'name' => 'Other', 'type' => 'income']);
        $otherSub = SubCategory::create(['created_by_user_id' => $other->id, 'finance_scope_id' => $otherScope->id, 'category_id' => $otherCategory->id, 'name' => 'Other leaf']);
        Transaction::create(['created_by_user_id' => $other->id, 'finance_scope_id' => $otherScope->id,
            'account_id' => $otherAccount->id, 'sub_category_id' => $otherSub->id, 'name' => 'Foreign transaction',
            'type' => 'income', 'status' => 'settled', 'amount' => '999', 'transaction_date' => '2026-01-15']);
        $this->get('/personal/finance/reports/transactions/all?account_id='.$otherAccount->id)->assertSessionHasErrors('account_id');
        $this->get('/personal/finance/reports/transactions/all')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('items', 4));
        $csv = $this->get('/personal/finance/reports/transactions/all/export')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Foreign transaction', $csv);
        $this->get('/personal/finance/reports/transactions/invalid')->assertNotFound();
    }

    public function test_report_drilldown_excludes_voided_unsettled_unknown_and_other_currencies(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['currency_code' => 'VND']);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Detail account', 'currency' => 'VND', 'opening_balance' => '0']);
        $category = Category::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Detail expense', 'type' => 'expense']);
        $sub = SubCategory::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'category_id' => $category->id, 'name' => 'Detail leaf']);
        $create = fn (string $name, string $type, string $status, ?string $date, ?string $due) => Transaction::create([
            'created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id,
            'sub_category_id' => $sub->id, 'name' => $name, 'type' => $type, 'status' => $status,
            'amount' => '10', 'transaction_date' => $date, 'due_date' => $due,
        ]);
        $create('Actual', 'expense', 'settled', '2026-01-10', null);
        $create('Planned', 'upcoming_expense', 'upcoming', null, '2026-01-20');
        $create('Pending actual', 'expense', 'pending', '2026-01-12', null);
        $create('Outside month', 'expense', 'settled', '2026-02-01', null);
        $unknown = $create('Unknown currency', 'expense', 'settled', '2026-01-11', null);
        $otherCurrency = $create('Other currency', 'expense', 'settled', '2026-01-13', null);
        \Illuminate\Support\Facades\DB::table('transactions')->where('id', $unknown->id)->update(['currency_snapshot' => null]);
        \Illuminate\Support\Facades\DB::table('transactions')->where('id', $otherCurrency->id)->update(['currency_snapshot' => 'USD']);
        $voided = $create('Voided', 'expense', 'settled', '2026-01-14', null);
        $voided->delete();

        $query = http_build_query(['report_view' => '1', 'report_currency' => 'VND', 'report_direction' => 'expense',
            'date_from' => '2026-01-01', 'date_to' => '2026-01-31', 'account_id' => $account->id, 'sub_category_id' => $sub->id]);
        $this->actingAs($user)->get('/personal/finance/transactions?'.$query)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('items.total', 2)
                ->where('items.data.0.name', 'Planned')->where('items.data.1.name', 'Actual')
                ->where('filters.report_view', '1'));
    }

    public function test_empty_dashboard_uses_personal_currency_not_system_default(): void
    {
        config(['finmanage.currency' => 'VND']);
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['currency_code' => 'USD']);

        $this->actingAs($user)->get('/personal/finance')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/Dashboard')
                ->where('summary_by_currency.USD.balance', '0.000')
                ->missing('summary_by_currency.VND'));

        $scope->update(['currency_code' => null]);
        $this->get('/personal/finance')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary_by_currency', [])->where('summary', null));
    }

    public function test_empty_report_uses_the_personal_scope_currency(): void
    {
        config(['finmanage.currency' => 'VND']);
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['currency_code' => 'USD']);

        $this->actingAs($user)->get('/personal/finance/reports')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/Reports')
                ->where('summary_by_currency.USD.income_total', '0.000')
                ->where('summary_by_currency.USD.expense_total', '0.000')
                ->missing('summary_by_currency.VND'));
    }

    public function test_report_filters_actual_by_transaction_date_and_planned_by_due_date(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['currency_code' => 'VND']);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Report account', 'currency' => 'VND', 'opening_balance' => '0']);
        $category = Category::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Food', 'type' => 'expense']);
        $sub = SubCategory::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'category_id' => $category->id, 'name' => 'Meals']);

        foreach ([
            ['income', 'settled', '40', '2026-01-10', null],
            ['expense', 'settled', '100', '2026-01-11', '2025-12-31'],
            ['upcoming_expense', 'upcoming', '50', null, '2026-01-12'],
            ['expense', 'settled', '70', '2026-02-01', '2026-01-10'],
        ] as [$type, $status, $amount, $date, $due]) {
            Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                'account_id' => $account->id, 'sub_category_id' => $sub->id, 'type' => $type,
                'status' => $status, 'name' => $amount === '50' ? '=Report 50' : 'Report '.$amount, 'amount' => $amount,
                'transaction_date' => $date, 'due_date' => $due]);
        }

        $this->actingAs($user)->get('/personal/finance/reports?date_from=2026-01-01&date_to=2026-01-31')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/Reports')
                ->where('summary_by_currency.VND.income_total', '40.000')
                ->where('summary_by_currency.VND.expense_total', '100.000')
                ->where('summary_by_currency.VND.net_total', '-60.000')
                ->where('summary_by_currency.VND.upcoming_expense_total', '50.000')
                ->where('monthly_rows.0.month', '2026-01')
                ->where('monthly_rows.0.upcoming_expense_total', '50.000'));

        foreach (['monthly', 'income-vs-expense', 'categories'] as $view) {
            $this->get('/personal/finance/reports/analysis/'.$view.'?date_from=2026-01-01&date_to=2026-01-31')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('Personal/Reports')
                    ->where('report_view', $view)
                    ->where('summary_by_currency.VND.income_total', '40.000')
                    ->where('summary_by_currency.VND.expense_total', '100.000')
                    ->where('monthly_rows.0.upcoming_expense_total', '50.000'));
        }
        $this->get('/personal/finance/reports/analysis/not-a-report')->assertNotFound();
        $actualCsv = $this->get('/personal/finance/reports/export?date_from=2026-01-01&date_to=2026-01-31&only_actual=1')->assertOk()->streamedContent();
        $this->assertStringContainsString('Report 40', $actualCsv);
        $this->assertStringContainsString('Report 100', $actualCsv);
        $this->assertStringNotContainsString('Report 50', $actualCsv);

        $query = http_build_query(['date_from' => '2026-01-01', 'date_to' => '2026-01-31',
            'type' => 'expense', 'account_id' => $account->id, 'sub_category_id' => $sub->id]);
        $this->actingAs($user)->get('/personal/finance/reports?'.$query)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/Reports')
                ->where('summary_by_currency.VND.income_total', '0.000')
                ->where('summary_by_currency.VND.expense_total', '100.000')
                ->where('summary_by_currency.VND.upcoming_expense_total', '50.000'));

        $csv = $this->actingAs($user)->get('/personal/finance/reports/export?'.$query)->assertOk()->streamedContent();
        $this->assertStringContainsString('Ngày', $csv);
        $this->assertStringContainsString('Chi dự kiến', $csv);
        $this->assertStringContainsString('Report 100', $csv);
        $this->assertStringContainsString("'=Report 50", $csv);
        $this->assertStringNotContainsString('Report 40', $csv);
        $this->assertStringNotContainsString('Report 70', $csv);

        $englishCsv = $this->actingAs($user)->withSession(['language' => 'en'])
            ->get('/personal/finance/reports/export?'.$query)->assertOk()->streamedContent();
        $this->assertStringContainsString('Upcoming expense', $englishCsv);
        $this->assertStringContainsString('Date', $englishCsv);
    }

    public function test_report_rejects_foreign_scope_filters_and_invalid_date_ranges(): void
    {
        app()->setLocale('vi');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $otherScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($other);
        $account = Account::create(['created_by_user_id' => $other->id, 'finance_scope_id' => $otherScope->id,
            'name' => 'Foreign account', 'currency' => $otherScope->currency_code, 'opening_balance' => '0']);

        $this->actingAs($owner)->get('/personal/finance/reports?account_id='.$account->id)
            ->assertSessionHasErrors('account_id');
        $this->actingAs($owner)->get('/personal/finance/reports/export?account_id='.$account->id)
            ->assertSessionHasErrors('account_id');
        $this->actingAs($owner)->get('/personal/finance/reports?date_from=2026-02-01&date_to=2026-01-01')
            ->assertSessionHasErrors(['date_to' => 'Trường Đến ngày phải là ngày từ Từ ngày trở đi.']);
        $this->actingAs($owner)->get('/personal/finance/reports?date_to=2026-01-01')->assertOk();
    }

    public function test_report_export_contains_all_matching_rows(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Account', 'currency' => $scope->currency_code, 'opening_balance' => '0']);
        $category = Category::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Expense', 'type' => 'expense']);
        $sub = SubCategory::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'category_id' => $category->id, 'name' => 'Items']);
        for ($i = 1; $i <= 25; $i++) {
            Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                'account_id' => $account->id, 'sub_category_id' => $sub->id, 'type' => 'expense', 'status' => 'settled',
                'name' => 'Row-'.$i, 'amount' => '1', 'transaction_date' => '2026-01-01']);
        }

        $csv = $this->actingAs($user)->get('/personal/finance/reports/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('Row-1', $csv);
        $this->assertStringContainsString('Row-25', $csv);
        $this->assertSame(26, substr_count(trim($csv), "\n") + 1);
    }

    public function test_report_and_export_follow_scope_timezone_and_currency_changes(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['currency_code' => 'VND', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        $category = Category::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Category', 'type' => 'expense']);
        $sub = SubCategory::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'category_id' => $category->id, 'name' => 'Leaf']);
        Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $sub->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Changed fact', 'amount' => '25000', 'transaction_date' => '2026-01-01']);

        $preview = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class)->create($scope->fresh(), $user, 'America/Los_Angeles');
        app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $user, (string) \Illuminate\Support\Str::uuid());
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class, new \App\Services\Scopes\StandaloneCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($scope->fresh(), $user, 'USD', '0.00004');
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $user, (string) \Illuminate\Support\Str::uuid());

        $query = '?date_from=2025-12-31&date_to=2025-12-31';
        $this->actingAs($user)->get('/personal/finance/reports'.$query)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary_by_currency.USD.expense_total', '1.000')
                ->where('monthly_rows.0.month', '2025-12'));
        $csv = $this->actingAs($user)->get('/personal/finance/reports/export'.$query)->assertOk()->streamedContent();
        $this->assertStringContainsString('2025-12-31', $csv);
        $this->assertStringContainsString('1.000,USD', $csv);
    }

    public function test_report_blocks_an_active_conversion_without_blocking_another_personal_scope(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => 'personal-report-active-change', 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => 'timezone-1', 'scope_id' => $scope->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);

        $this->actingAs($user)->get('/personal/finance/reports')->assertStatus(409);
        $this->actingAs($other)->get('/personal/finance/reports')->assertOk();
    }

    public function test_dashboard_and_calendar_block_an_active_conversion(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => 'personal-dashboard-active-change', 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => 'timezone-1', 'scope_id' => $scope->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);

        $this->actingAs($user)->get('/personal/finance')->assertStatus(409);
        $this->actingAs($user)->get('/personal/finance/calendar')->assertStatus(409);
    }

    public function test_personal_readers_publish_the_timezone_from_the_same_scope_snapshot(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $old = ['kind' => 'personal', 'id' => $scope->id, 'businessTimezone' => 'America/Los_Angeles',
            'businessToday' => '2026-01-01'];
        $request = \Illuminate\Http\Request::create('/personal/finance', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('personalFinanceScope', $scope);
        foreach ([\App\Http\Controllers\Personal\PersonalReportController::class,
            \App\Http\Controllers\Personal\PersonalDashboardController::class,
            \App\Http\Controllers\Personal\PersonalTransactionController::class] as $class) {
            \Inertia\Inertia::share(['activeScope' => $old, 'availableScopes' => ['active' => $old]]);
            $controller = app($class);
            $inertia = $controller instanceof \App\Http\Controllers\Personal\PersonalDashboardController
                ? $controller($request) : $controller->index($request);
            $props = $inertia->toResponse($request)->getData(true)['props'];
            $this->assertSame('Asia/Ho_Chi_Minh', $props['activeScope']['businessTimezone']);
            $this->assertSame('Asia/Ho_Chi_Minh', $props['availableScopes']['active']['businessTimezone']);
            $this->assertSame(app(\App\Services\Scopes\BusinessClock::class)->today('Asia/Ho_Chi_Minh'), $props['activeScope']['businessToday']);
        }
    }

    public function test_transaction_listing_blocks_an_active_conversion(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => 'personal-transaction-list-active-change', 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => 'timezone-1', 'scope_id' => $scope->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        $this->actingAs($user)->get('/personal/finance/transactions')->assertStatus(409);
    }

    public function test_personal_accounts_budgets_and_goals_block_an_active_conversion(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => 'personal-assets-active-change', 'run_type' => 'timezone_change', 'status' => 'applying',
            'rule_version' => 'timezone-1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        foreach (['accounts', 'budgets', 'goals'] as $page) {
            $this->actingAs($user)->get('/personal/finance/'.$page)->assertStatus(409);
        }
    }

    public function test_linked_personal_views_wait_for_relevant_team_but_not_an_unrelated_team(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $user = User::factory()->create();
        app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $owner = User::factory()->create();
        $team = \App\Models\FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id,
            'name' => 'Related team', 'code' => 'P02-READ-LINKED', 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        $other = \App\Models\FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id,
            'name' => 'Unrelated team', 'code' => 'P02-READ-OTHER', 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        $hidden = \App\Models\FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id,
            'name' => 'Member without visible data', 'code' => 'P02-READ-HIDDEN', 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $user->id, 'status' => 'active']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $hidden->id, 'user_id' => $user->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $team->id, 'name' => 'P02 linked reader',
            'slug' => 'p02-linked-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('teams.contributions.create');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $team, $role->id);
        $batch = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $team->id,
            'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'status' => 'closed']);
        \App\Models\TeamMemberSettlement::create(['finance_scope_id' => $team->id, 'batch_id' => $batch->id,
            'member_user_id' => $user->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        $runs = [];
        foreach ([$team, $other, $hidden] as $item) {
            $runs[$item->id] = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
                'run_key' => 'personal-linked-'.$item->id, 'run_type' => 'timezone_change', 'status' => 'applying',
                'rule_version' => 'timezone-1', 'scope_id' => $item->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $other->id)->update(['active_change_id' => $runs[$other->id]]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $hidden->id)->update(['active_change_id' => $runs[$hidden->id]]);
        foreach (['contributions', 'team-payments'] as $page) {
            $this->actingAs($user)->get('/personal/finance/'.$page)->assertOk();
        }
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $runs[$team->id]]);
        foreach (['contributions', 'team-payments'] as $page) {
            $this->actingAs($user)->get('/personal/finance/'.$page)->assertStatus(409);
        }
    }

    public function test_report_separates_currencies_and_excludes_unsettled_and_unknown_amounts(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $category = Category::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $sub = SubCategory::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Food']);
        $scope->update(['currency_code' => null]); // Legacy mixed-currency data.
        foreach ([['VND', '100', 'settled'], ['USD', '5.25', 'settled'], ['USD', '10', 'upcoming'], [null, '50', 'settled']] as [$currency, $amount, $status]) {
            $account = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'Account '.uniqid(), 'currency' => $currency ?? 'VND', 'opening_balance' => '0']);
            $transaction = \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id, 'sub_category_id' => $sub->id, 'global_sub_category_id' => $sub->id, 'type' => 'expense', 'status' => $status, 'name' => 'Expense '.$amount, 'amount' => $amount, 'transaction_date' => '2026-07-01']);
            if ($currency === null) {
                \Illuminate\Support\Facades\DB::table('transactions')->where('id', $transaction->id)->update(['currency_snapshot' => null]);
            }
        }

        $this->actingAs($user)->get('/personal/finance/reports')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/Reports')
                ->where('summary', null)
                ->where('summary_by_currency.VND.expense_total', '100.000')
                ->where('summary_by_currency.USD.expense_total', '5.250')
                ->where('unknown_currency_count', 1)
                ->has('rows', 2));
    }
}
