<?php

namespace Tests\Feature\Teams;

use App\Models\Account;
use App\Models\Category;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamSettlementPaymentService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamSettlementReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_account_report_requires_account_permission_and_limits_visible_cashflow(): void
    {
        $f = $this->reportFixture();
        $team = $f['team'];
        $service = app(TeamScopeService::class);
        $role = $service->roleForKey($team, 'team-member');
        $role->revokePermissionTo('accounts.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $url = "/teams/{$team->code}/reports/accounts";
        $this->actingAs($f['member']->fresh())->get("/teams/{$team->code}/reports/hub")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can_view_accounts', false));
        $this->actingAs($f['member']->fresh())->get($url)->assertForbidden();
        $role->givePermissionTo('accounts.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($f['member']->fresh())->get($url.'?date_from=2026-07-01&date_to=2026-07-31')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/AccountReport')->has('rows', 1)
                ->where('rows.0.name', 'Team Wallet')->where('rows.0.expense_total', '100.000')->where('can_export', false));
        $this->get($url.'/export')->assertForbidden();
        $csv = $this->actingAs($f['owner'])->get($url.'/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('100.000', $csv);
        $this->assertStringNotContainsString('Personal Wallet', $csv);
        $response = $this->get($url.'/export')->assertOk();
        $service->roleForKey($team, 'team-owner')->revokePermissionTo('accounts.view');
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('Revoked account permission must prevent output.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    public function test_team_transaction_reports_require_detail_permission_and_recheck_before_export(): void
    {
        $fixture = $this->reportFixture();
        $team = $fixture['team'];
        $service = app(TeamScopeService::class);
        $memberRole = $service->roleForKey($team, 'team-member');
        $memberRole->revokePermissionTo('transactions.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $base = "/teams/{$team->code}/reports";
        $this->actingAs($fixture['member']->fresh())->get($base.'/hub')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Teams/ReportHub')->where('can_view_transactions', false));
        $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can_view_transactions', false)->has('recent_transactions', 0));
        $this->get($base.'/transactions/expense')->assertForbidden();
        $original = Transaction::query()->where('finance_scope_id', $team->id)->firstOrFail();
        $planned = $original->replicate();
        $planned->fill(['name' => 'Planned team expense', 'type' => 'upcoming_expense', 'status' => 'upcoming',
            'transaction_date' => null, 'due_date' => '2026-08-12', 'amount' => '50']);
        $planned->save();
        $hiddenCategory = Category::create(['created_by_user_id' => $fixture['owner']->id, 'finance_scope_id' => $team->id, 'name' => 'Hidden team category', 'type' => 'expense']);
        $hiddenLeaf = SubCategory::create(['created_by_user_id' => $fixture['owner']->id, 'finance_scope_id' => $team->id, 'category_id' => $hiddenCategory->id, 'name' => 'Hidden team leaf']);
        $hidden = $original->replicate();
        $hidden->fill(['name' => 'Hidden team transaction', 'sub_category_id' => $hiddenLeaf->id, 'amount' => '9999']);
        $hidden->save();
        $memberRole->givePermissionTo('transactions.view');
        $memberRole->givePermissionTo('reports.export');
        $memberRole->revokePermissionTo('accounts.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($fixture['member']->fresh())->get($base.'/transactions/expense')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('items', 1)->where('items.0.account', null)
                ->where('can_view_accounts', false)->where('summary_by_currency.VND.expense_total', '100.000'));
        $memberCsv = $this->get($base.'/transactions/expense/export')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Hidden team transaction', $memberCsv);
        $this->assertStringNotContainsString('Team Wallet', $memberCsv);
        $this->actingAs($fixture['owner'])->get($base.'/transactions/upcoming-expense?date_from=2026-08-01&date_to=2026-08-31')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/TransactionReport')->has('items', 1)
                ->where('items.0.name', 'Planned team expense')->where('summary_by_currency.VND.upcoming_expense_total', '50.000'));
        $csv = $this->get($base.'/transactions/upcoming-expense/export?date_from=2026-08-01')->assertOk()->streamedContent();
        $this->assertStringContainsString('Planned team expense', $csv);
        $this->assertStringNotContainsString('Personal Wallet', $csv);
        $response = $this->get($base.'/transactions/expense/export')->assertOk();
        $service->roleForKey($team, 'team-owner')->revokePermissionTo('transactions.view');
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('Revoked transaction permission must prevent export.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    public function test_monthly_cashflow_uses_the_same_scoped_period_and_keeps_planned_separate(): void
    {
        $fixture = $this->reportFixture();
        $team = $fixture['team'];
        $original = Transaction::query()->where('finance_scope_id', $team->id)->firstOrFail();
        foreach ([['upcoming_expense', 'upcoming', '50', null, '2026-07-12'],
            ['expense', 'settled', '70', '2026-08-01', null]] as [$type, $status, $amount, $date, $due]) {
            Transaction::create(['created_by_user_id' => $fixture['owner']->id, 'finance_scope_id' => $team->id,
                'account_id' => $original->account_id, 'sub_category_id' => $original->sub_category_id,
                'type' => $type, 'status' => $status, 'name' => 'Monthly fixture', 'amount' => $amount,
                'transaction_date' => $date, 'due_date' => $due]);
        }
        $hiddenCategory = Category::create(['created_by_user_id' => $fixture['owner']->id,
            'finance_scope_id' => $team->id, 'name' => 'Hidden monthly category', 'type' => 'expense']);
        $hiddenLeaf = SubCategory::create(['created_by_user_id' => $fixture['owner']->id,
            'finance_scope_id' => $team->id, 'category_id' => $hiddenCategory->id, 'name' => 'Hidden monthly leaf']);
        Transaction::create(['created_by_user_id' => $fixture['owner']->id, 'finance_scope_id' => $team->id,
            'account_id' => $original->account_id, 'sub_category_id' => $hiddenLeaf->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Hidden monthly amount',
            'amount' => '9999', 'transaction_date' => '2026-08-01']);

        $url = "/teams/{$team->code}/reports";
        $this->actingAs($fixture['owner'])->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('monthly_rows', 2)
                ->where('monthly_rows.0.month', '2026-07')
                ->where('monthly_rows.0.expense_total', '100.000')
                ->where('monthly_rows.0.upcoming_expense_total', '50.000')
                ->where('monthly_rows.1.month', '2026-08')
                ->where('monthly_rows.1.expense_total', '70.000'));
        $this->get($url.'?date_from=2026-08-01&date_to=2026-08-31&contribution_status=confirmed')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('monthly_rows', 1)
                ->where('monthly_rows.0.month', '2026-08')
                ->where('monthly_rows.0.expense_total', '70.000')
                ->where('contribution_filters.contribution_status', 'confirmed'));
        foreach (['monthly', 'income-vs-expense', 'categories'] as $view) {
            $this->get($url.'/analysis/'.$view.'?date_from=2026-08-01&date_to=2026-08-31')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('Teams/Reports')
                    ->where('report_view', $view)->has('monthly_rows', 1)->where('monthly_rows.0.expense_total', '70.000'));
        }
        $this->get($url.'/analysis/invalid')->assertNotFound();
        $monthlyCsv = $this->get($url.'/cashflow/export?report_section=monthly')->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-07', $monthlyCsv);
        $this->assertStringContainsString('50.000', $monthlyCsv);
        $this->assertStringNotContainsString('9999', $monthlyCsv);
        $actualCsv = $this->get($url.'/cashflow/export?report_section=income-vs-expense')->assertOk()->streamedContent();
        $this->assertStringContainsString('100.000', $actualCsv);
        $this->assertStringNotContainsString('50.000', $actualCsv);
    }

    public function test_cashflow_report_filters_by_effective_date_and_separates_planned_amounts(): void
    {
        $fixture = $this->reportFixture();
        $team = $fixture['team'];
        $expense = Transaction::query()->where('finance_scope_id', $team->id)->firstOrFail();
        Transaction::create([
            'created_by_user_id' => $fixture['owner']->id, 'finance_scope_id' => $team->id,
            'account_id' => $expense->account_id, 'sub_category_id' => $expense->sub_category_id,
            'type' => 'upcoming_expense', 'status' => 'upcoming', 'name' => 'Planned event',
            'amount' => '50', 'due_date' => '2026-07-12',
        ]);
        Transaction::create([
            'created_by_user_id' => $fixture['owner']->id, 'finance_scope_id' => $team->id,
            'account_id' => $expense->account_id, 'sub_category_id' => $expense->sub_category_id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Next month',
            'amount' => '70', 'transaction_date' => '2026-08-01',
        ]);
        $this->actingAs($fixture['owner'])->get("/teams/{$team->code}/reports?date_from=2026-07-01&date_to=2026-07-31")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('summary_by_currency.VND.expense_total', '100.000')
                ->where('summary_by_currency.VND.upcoming_expense_total', '50.000')
                ->where('summary_by_currency.VND.transaction_count', 1)
                ->where('filters.date_from', '2026-07-01')->where('filters.date_to', '2026-07-31'));
    }

    public function test_cashflow_csv_requires_export_permission_and_uses_the_same_period(): void
    {
        $fixture = $this->reportFixture();
        $team = $fixture['team'];
        $expense = Transaction::query()->where('finance_scope_id', $team->id)->firstOrFail();
        foreach ([['upcoming_expense', 'upcoming', '50', null, '2026-07-12'], ['expense', 'settled', '70', '2026-08-01', null]] as [$type, $status, $amount, $date, $due]) {
            Transaction::create(['created_by_user_id' => $fixture['owner']->id, 'finance_scope_id' => $team->id,
                'account_id' => $expense->account_id, 'sub_category_id' => $expense->sub_category_id,
                'type' => $type, 'status' => $status, 'name' => 'Extra', 'amount' => $amount,
                'transaction_date' => $date, 'due_date' => $due]);
        }
        $url = "/teams/{$team->code}/reports/cashflow/export?date_from=2026-07-01&date_to=2026-07-31";
        $this->actingAs($fixture['member'])->get($url)->assertForbidden();
        $this->assertContains('reports.export', app(TeamScopeService::class)->assignablePermissionKeys());
        $response = $this->actingAs($fixture['owner'])->get($url)->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('100.000', $csv);
        $this->assertStringContainsString('50.000', $csv);
        $this->assertStringNotContainsString('70.000', $csv);
        $expense->subCategory->update(['name' => '=formula']);
        $this->assertStringContainsString("'=formula", $this->get($url)->assertOk()->streamedContent());
        $this->get("/teams/{$team->code}/reports?date_from=2026-08-01&date_to=2026-07-01")->assertSessionHasErrors('date_to');
    }

    public function test_cashflow_csv_rechecks_revoked_export_and_category_grants_before_streaming(): void
    {
        $fixture = $this->reportFixture();
        $team = $fixture['team'];
        $role = app(TeamScopeService::class)->roleForKey($team, 'team-owner');
        $role->givePermissionTo('reports.export');
        $url = "/teams/{$team->code}/reports/cashflow/export";
        $response = $this->actingAs($fixture['owner'])->get($url)->assertOk();
        $role->revokePermissionTo('reports.export');
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('Revoked export permission must prevent output.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
        $role->givePermissionTo('reports.export');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $response = $this->actingAs($fixture['owner']->fresh())->get($url)->assertOk();
        app(\App\Services\Auth\RolePermissionService::class)->syncCategoryScope($role, []);
        $this->assertStringNotContainsString('100.000', $response->streamedContent());
    }

    public function test_existing_team_owner_receives_new_report_export_permission_without_granting_members(): void
    {
        $fixture = $this->reportFixture();
        $service = app(TeamScopeService::class);
        $ownerRole = $service->roleForKey($fixture['team'], 'team-owner');
        $memberRole = $service->roleForKey($fixture['team'], 'team-member');
        $ownerRole->revokePermissionTo('reports.export');
        $migration = require database_path('migrations/2026_12_26_000001_add_team_owner_report_export_permission.php');
        $migration->up();
        $migration->up();
        $this->assertTrue($ownerRole->fresh()->hasPermissionTo('reports.export'));
        $this->assertFalse($memberRole->fresh()->hasPermissionTo('reports.export'));
    }

    public function test_empty_team_totals_use_team_currency_without_writing_metadata(): void
    {
        $this->seed(PermissionSeeder::class);
        config(['finmanage.currency' => 'VND']);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Empty USD']);
        $team->update(['currency_code' => null, 'metadata' => ['currency' => 'USD']]); // Legacy Team.
        $before = $team->fresh()->getAttributes();

        $this->actingAs($owner)->get("/teams/{$team->code}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('balance_by_currency.USD', '0.000')
                ->missing('balance_by_currency.VND'));
        $this->get("/teams/{$team->code}/reports")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary_by_currency.USD.income_total', '0.000')
                ->where('contribution_summary_by_currency.USD.total_amount', '0.000')
                ->missing('summary_by_currency.VND')->missing('contribution_summary_by_currency.VND'));
        $this->assertSame($before, $team->fresh()->getAttributes());
    }

    public function test_empty_team_distinguishes_unset_currency_from_inconsistent_history(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Unset currency']);
        $team->update(['currency_code' => null]); // Legacy Team.
        $this->actingAs($owner);
        foreach (['', '/reports'] as $suffix) {
            $this->get("/teams/{$team->code}{$suffix}")->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('team_currency_status', 'unset')
                    ->where($suffix === '' ? 'balance_by_currency' : 'summary_by_currency', []));
        }
        $this->assertArrayNotHasKey('currency', $team->fresh()->metadata ?? []);
        \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'name' => 'USD wallet', 'opening_balance' => '0', 'currency' => 'USD']);
        $this->get("/teams/{$team->code}/reports")->assertInertia(fn (Assert $page) => $page
            ->where('summary_by_currency.USD.transaction_count', 0)
            ->where('contribution_summary_by_currency.USD.total_count', 0));
        $team->update(['metadata' => ['currency' => 'VND']]);
        $this->get("/teams/{$team->code}/reports")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('team_currency_status', 'unknown')->where('summary', null)->where('contribution_summary', null));
    }

    public function test_upcoming_only_team_reports_zero_in_its_own_currency(): void
    {
        $fixture = $this->reportFixture();
        $team = $fixture['team'];
        $team->update(['currency_code' => 'USD']);
        Account::where('finance_scope_id', $team->id)->update(['currency' => 'USD']);
        $this->assertGreaterThan(0, DB::table('transactions')->where('finance_scope_id', $team->id)
            ->update(['status' => 'upcoming', 'currency_snapshot' => 'USD']));

        $this->actingAs($fixture['owner'])->get("/teams/{$team->code}/reports")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary_by_currency.USD.transaction_count', 0)
                ->where('contribution_summary_by_currency.USD.confirmed_amount', '0.000')
                ->where('team_currency_status', null));
    }

    public function test_restricted_team_dashboard_never_supplies_a_zero_balance(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $service = app(TeamScopeService::class);
        $team = $service->createTeam($owner, ['name' => 'Restricted', 'currency' => 'USD']);
        $service->addAcceptedMember($team, $member);
        $this->actingAs($member)->get("/teams/{$team->code}")->assertInertia(fn (Assert $page) => $page
            ->where('summary.balance', null)->where('balance_by_currency', [])
            ->where('team_currency_status', null));
    }

    public function test_team_settlement_page_waits_for_the_viewers_personal_conversion(): void
    {
        $fixture = $this->reportFixture();
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($fixture['member']);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'team-view-personal-change', 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => 'timezone-1', 'scope_id' => $personal->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $personal->id)->update(['active_change_id' => $run]);

        $this->actingAs($fixture['member'])->get("/teams/{$fixture['team']->code}/settlements")->assertStatus(409);
        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/settlements")->assertOk();
    }

    public function test_team_report_shows_verified_settlement_debt_and_confirmed_payments(): void
    {
        $fixture = $this->reportFixture();
        $transactionId = $fixture['settlement']->splits()->firstOrFail()->transaction_id;
        DB::table('transactions')->where('id', $transactionId)->update(['currency_snapshot' => 'VND']);

        $assertDebt = function (string $paid, string $remaining) use ($fixture): void {
            $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
                ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('debt_summary.currency', 'VND')
                ->where('debt_summary.due', '100.000')
                ->where('debt_summary.paid', $paid)
                ->where('debt_summary.remaining', $remaining));
        };

        $assertDebt('0.000', '100.000');
        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $fixture['settlement'], '40.000', $fixture['member'], $fixture['paymentInput'],
        );
        $assertDebt('0.000', '100.000');
        $this->get("/teams/{$fixture['team']->code}/reports/settlements")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.0.paid', '0.000')->where('rows.0.remaining', '100.000'));
        app(TeamSettlementPaymentService::class)->confirmPayment($payment, $fixture['owner']);
        $assertDebt('40.000', '60.000');
        $this->get("/teams/{$fixture['team']->code}/reports/settlements")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Teams/SettlementReport')
                ->has('rows', 1)->where('rows.0.due', '100.000')->where('rows.0.paid', '40.000')
                ->where('rows.0.remaining', '60.000')->where('rows.0.currency', 'VND'));
        $this->get("/teams/{$fixture['team']->code}/reports/settlements?date_from=2026-08-01")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->has('rows', 0));
        $detailCsv = $this->get("/teams/{$fixture['team']->code}/reports/settlements/export")->assertOk()->streamedContent();
        $this->assertStringContainsString('60.000', $detailCsv);
        $detailResponse = $this->get("/teams/{$fixture['team']->code}/reports/settlements/export")->assertOk();
        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports?date_from=2020-01-01&date_to=2020-01-31")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('debt_summary.remaining', '60.000')
                ->has('debt_as_of')->where('can_export_debt', true));
        $url = "/teams/{$fixture['team']->code}/reports/debt/export";
        $csv = $this->get($url)->assertOk()->streamedContent();
        $this->assertStringContainsString('100.000', $csv);
        $this->assertStringContainsString('40.000', $csv);
        $this->assertStringContainsString('60.000', $csv);
        $response = $this->get($url)->assertOk();
        $role = app(TeamScopeService::class)->roleForKey($fixture['team'], 'team-owner');
        $role->revokePermissionTo('teams.settlements.view');
        $level = ob_get_level();
        try {
            $detailResponse->streamedContent();
            $this->fail('Revoked settlement permission must prevent detail output.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('Revoked debt permission must prevent output.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
        $role->givePermissionTo('teams.settlements.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($fixture['member'])->get($url)->assertForbidden();
        DB::table('transactions')->where('id', $payment->personal_transaction_id)->update(['currency_snapshot' => 'USD']);
        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('debt_summary', null)->where('debt_summary_unavailable', true));
        $this->get("/teams/{$fixture['team']->code}/reports/settlements")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('unavailable', true)->has('rows', 0));
        $detail = $this->get("/teams/{$fixture['team']->code}/reports/settlements/export")->assertOk();
        $level = ob_get_level();
        try {
            $detail->streamedContent();
            $this->fail('Unavailable settlement detail must not produce misleading CSV.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(409, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
        $response = $this->get($url)->assertOk();
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('Unavailable debt must not produce a misleading CSV.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(409, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    public function test_team_report_does_not_sum_debt_with_unverified_currency(): void
    {
        $fixture = $this->reportFixture();
        $transactionId = $fixture['settlement']->splits()->firstOrFail()->transaction_id;
        DB::table('transactions')->where('id', $transactionId)->update(['currency_snapshot' => null]);
        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('debt_summary', null)
            ->where('debt_summary_unavailable', true));
    }

    public function test_debt_export_rechecks_category_grants_before_streaming(): void
    {
        $fixture = $this->reportFixture();
        $source = $fixture['settlement']->splits()->firstOrFail()->transaction_id;
        DB::table('transactions')->where('id', $source)->update(['currency_snapshot' => 'VND']);
        $role = app(TeamScopeService::class)->roleForKey($fixture['team'], 'team-owner');
        $url = "/teams/{$fixture['team']->code}/reports/debt/export";
        $response = $this->actingAs($fixture['owner'])->get($url)->assertOk();
        $detailResponse = $this->get("/teams/{$fixture['team']->code}/reports/settlements/export")->assertOk();
        app(\App\Services\Auth\RolePermissionService::class)->syncCategoryScope($role, []);
        $this->assertStringNotContainsString('100.000', $response->streamedContent());
        $this->assertStringNotContainsString('100.000', $detailResponse->streamedContent());
    }

    public function test_team_views_do_not_infer_or_combine_unknown_transaction_currency(): void
    {
        $fixture = $this->reportFixture();
        $transactionId = $fixture['settlement']->splits()->firstOrFail()->transaction_id;
        DB::table('transactions')->where('id', $transactionId)->update(['currency_snapshot' => null]);

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/transactions")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('unknown_currency_count', 1)->where('summary', null)
            ->missing('summary_by_currency.UNKNOWN'));
        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('unknown_currency_count', 1)->where('balance_by_currency', []));
    }

    public function test_team_debt_report_respects_member_visibility_and_approved_adjustments(): void
    {
        $fixture = $this->reportFixture();
        $other = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($fixture['team'], $other);
        $otherDebt = TeamMemberSettlement::create([
            'batch_id' => $fixture['batch']->id, 'finance_scope_id' => $fixture['team']->id,
            'member_user_id' => $other->id, 'amount_due' => '20', 'amount_paid' => '0', 'status' => 'open',
        ]);
        TeamTransactionSplit::create([
            'transaction_id' => $fixture['settlement']->splits()->firstOrFail()->transaction_id,
            'finance_scope_id' => $fixture['team']->id, 'member_user_id' => $other->id,
            'team_member_settlement_id' => $otherDebt->id, 'amount' => '20',
            'status' => TeamTransactionSplit::STATUS_INCLUDED, 'created_by_user_id' => $fixture['owner']->id,
        ]);
        DB::table('settlement_adjustments')->insert([
            'team_member_settlement_id' => $fixture['settlement']->id, 'approved_by_user_id' => $fixture['owner']->id,
            'amount' => '-10', 'reason' => 'Approved correction', 'idempotency_key' => (string) Str::uuid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('debt_summary.remaining', '110.000'));
        $this->actingAs($fixture['member'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('debt_summary.remaining', '90.000'));
        $url = "/teams/{$fixture['team']->code}/reports/settlements";
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->has('rows', 1)->where('rows.0.due', '90.000'));
        app(TeamScopeService::class)->roleForKey($fixture['team'], 'team-member')->revokePermissionTo('teams.settlements.view');
        $this->actingAs($fixture['member'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('debt_summary', null)->where('debt_summary_unavailable', false));
        $this->get("/teams/{$fixture['team']->code}/reports/hub")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can_view_settlements', false));
        $this->get($url)->assertForbidden();
        $this->get($url.'/export')->assertForbidden();
    }

    public function test_team_debt_report_refuses_to_sum_an_inconsistent_split(): void
    {
        $fixture = $this->reportFixture();
        DB::table('team_transaction_splits')->where('team_member_settlement_id', $fixture['settlement']->id)
            ->update(['amount' => '99.000']);
        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('debt_summary', null)->where('debt_summary_unavailable', true));
    }

    public function test_team_debt_report_does_not_expose_another_members_hidden_category(): void
    {
        $fixture = $this->reportFixture();
        $split = $fixture['settlement']->splits()->with('transaction.subCategory')->firstOrFail();
        $ownerRole = app(TeamScopeService::class)->roleForKey($fixture['team'], 'team-owner');
        RoleCategoryPermission::query()->where('role_id', $ownerRole->id)
            ->where('category_id', $split->transaction->subCategory->category_id)->delete();

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('debt_summary', null)->where('debt_summary_unavailable', false));
        $this->actingAs($fixture['member'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('debt_summary.remaining', '100.000'));
    }

    public function test_settlement_payment_rejects_account_in_a_different_currency(): void
    {
        $fixture = $this->reportFixture();
        DB::table('accounts')
            ->where('id', $fixture['paymentInput']['personal_account_id'])
            ->update(['currency' => 'USD']);
        $before = Transaction::query()->count();

        try {
            app(TeamSettlementPaymentService::class)->submitPayment(
                $fixture['settlement'], '40', $fixture['member'], $fixture['paymentInput'],
            );
            $this->fail('A payment must not exchange currencies implicitly.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('personal_account_id', $exception->errors());
        }

        $this->assertSame($before, Transaction::query()->count());
        $this->assertDatabaseCount('team_settlement_payments', 0);
    }

    public function test_confirm_rejects_old_pending_payment_with_different_currency(): void
    {
        $fixture = $this->reportFixture();
        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $fixture['settlement'], '40', $fixture['member'], $fixture['paymentInput'],
        );
        DB::table('transactions')
            ->where('id', $payment->team_payment_transaction_id)->update(['currency_snapshot' => 'USD']);
        try {
            app(TeamSettlementPaymentService::class)->confirmPayment($payment, $fixture['owner']);
            $this->fail('An inconsistent historical payment must not be confirmed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }
        $this->assertSame('pending_confirmation', $payment->fresh()->status);
        $this->assertSame('0.000', $fixture['settlement']->fresh()->amount_paid);
    }

    public function test_team_report_separates_currency_and_ignores_upcoming_transactions(): void
    {
        $fixture = $this->reportFixture();
        $original = Transaction::query()->where('finance_scope_id', $fixture['team']->id)->firstOrFail();
        $fixture['team']->update(['currency_code' => null]); // Legacy mixed ledger.
        $usdAccount = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $fixture['owner']->id,
            'finance_scope_id' => $fixture['team']->id,
            'name' => 'USD wallet', 'currency' => 'USD', 'opening_balance' => '0',
        ]);
        $usd = $original->replicate();
        $usd->account_id = $usdAccount->id;
        $usd->name = 'USD expense';
        $usd->amount = '14.75';
        \Tests\Support\LegacyCurrencyFixture::saveTransaction($usd);
        $upcoming = $usd->replicate();
        $upcoming->name = 'Upcoming USD';
        $upcoming->status = 'upcoming';
        $upcoming->amount = '10';
        \Tests\Support\LegacyCurrencyFixture::saveTransaction($upcoming);

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary', null)
            ->where('summary_by_currency.VND.expense_total', '100.000')
            ->where('summary_by_currency.USD.expense_total', '14.750')
            ->where('debt_summary', null)
            ->has('category_rows', 2)
            ->has('recent_transactions', 2)
            ->where('recent_transactions.0.currency', 'USD'));
    }

    public function test_team_report_does_not_sum_transactions_of_unknown_currency(): void
    {
        $fixture = $this->reportFixture();
        $transaction = Transaction::query()->where('finance_scope_id', $fixture['team']->id)->firstOrFail();
        $other = $transaction->replicate();
        $other->name = 'Unknown currency expense';
        $other->save();
        DB::table('accounts')->where('id', $transaction->account_id)->update(['currency' => null]);
        DB::table('transactions')->whereIn('id', [$transaction->id, $other->id])->update(['currency_snapshot' => null]);

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('unknown_currency_count', 2)
            ->where('summary', null)
            ->where('summary_by_currency', [])
            ->has('category_rows', 0)
            ->has('recent_transactions', 2));
    }

    public function test_team_report_counts_real_transactions_without_double_counting_splits(): void
    {
        $fixture = $this->reportFixture();

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Teams/Reports')
                ->where('summary.income_total', '0.000')
                ->where('summary.expense_total', '100.000')
                ->where('summary.transaction_count', 1)
                ->where('debt_summary.remaining', '100.000')
                ->where('recent_transactions.0.name', 'Team Event'));

        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $fixture['settlement'],
            '40.000',
            $fixture['member'],
            $fixture['paymentInput'],
        );

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.income_total', '0.000')
                ->where('summary.expense_total', '100.000')
                ->where('summary.transaction_count', 1));

        app(TeamSettlementPaymentService::class)->confirmPayment($payment, $fixture['owner']);

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.income_total', '40.000')
                ->where('summary.expense_total', '100.000')
                ->where('summary.transaction_count', 2)
                ->where('debt_summary.remaining', '60.000'));

        $this->actingAs($fixture['member'])->get('/personal/finance/reports')
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.expense_total', '40.000'));
    }

    public function test_settlement_page_limits_member_rows_and_does_not_expose_personal_finance_dimensions(): void
    {
        $fixture = $this->reportFixture();
        $otherMember = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($fixture['team'], $otherMember);
        $otherSettlement = TeamMemberSettlement::create([
            'batch_id' => $fixture['batch']->id,
            'finance_scope_id' => $fixture['team']->id,
            'member_user_id' => $otherMember->id,
            'amount_due' => '20.000',
            'amount_paid' => '0.000',
            'status' => TeamMemberSettlement::STATUS_OPEN,
        ]);
        TeamTransactionSplit::create([
            'transaction_id' => $fixture['settlement']->splits()->firstOrFail()->transaction_id,
            'finance_scope_id' => $fixture['team']->id,
            'member_user_id' => $otherMember->id,
            'team_member_settlement_id' => $otherSettlement->id,
            'amount' => '20.000',
            'status' => TeamTransactionSplit::STATUS_INCLUDED,
            'created_by_user_id' => $fixture['owner']->id,
        ]);
        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $fixture['settlement'],
            '40.000',
            $fixture['member'],
            $fixture['paymentInput'],
        );

        DB::table('transactions')
            ->where('id', $payment->team_payment_transaction_id)
            ->update(['currency_snapshot' => 'USD']);

        $response = $this->actingAs($fixture['owner'])
            ->get("/teams/{$fixture['team']->code}/settlements")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Teams/Settlements/Index')
                ->has('settlements', 2)
                ->where('settlements.0.currency', 'VND')
                ->where('settlements.0.effective_due', '100.000')
                ->where('settlements.0.available_amount', '60.000')
                ->where('settlements.1.currency', 'VND')
                ->missing('settlements.0.splits')
                ->has('settlements.0.payments.0')
                ->where('settlements.0.payments.0.currency', 'USD')
                ->missing('settlements.0.payments.0.personal_account_id')
                ->missing('settlements.0.payments.0.personal_sub_category_id')
                ->missing('settlements.0.payments.0.personal_transaction'));
        $this->assertNotNull($response);

        $this->actingAs($fixture['member'])
            ->get("/teams/{$fixture['team']->code}/settlements")
            ->assertInertia(fn (Assert $page) => $page
                ->has('settlements', 1)
                ->where('settlements.0.member_user_id', $fixture['member']->id)
                ->where('settlements.0.payments.0.id', $payment->id));
    }

    /**
     * @return array<string, mixed>
     */
    private function reportFixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $teamService = app(TeamScopeService::class);
        $team = $teamService->createTeam($owner, ['name' => 'Report Team']);
        $teamService->addAcceptedMember($team, $member);
        $personalScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);

        $teamAccount = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Wallet',
            'currency' => 'VND',
            'opening_balance' => '0.000',
        ]);
        $teamExpenseCategory = Category::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Expense',
            'type' => 'expense',
        ]);
        $teamExpenseSubCategory = SubCategory::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'category_id' => $teamExpenseCategory->id,
            'name' => 'Event',
        ]);
        RoleCategoryPermission::firstOrCreate([
            'role_id' => $teamService->roleForKey($team, 'team-member')->id,
            'category_id' => $teamExpenseCategory->id,
        ]);
        RoleCategoryPermission::firstOrCreate([
            'role_id' => $teamService->roleForKey($team, 'team-owner')->id,
            'category_id' => $teamExpenseCategory->id,
        ]);
        $teamIncomeCategory = Category::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Income',
            'type' => 'income',
        ]);
        $teamIncomeSubCategory = SubCategory::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'category_id' => $teamIncomeCategory->id,
            'name' => 'Settlement',
        ]);
        RoleCategoryPermission::firstOrCreate([
            'role_id' => $teamService->roleForKey($team, 'team-member')->id,
            'category_id' => $teamIncomeCategory->id,
        ]);
        RoleCategoryPermission::firstOrCreate([
            'role_id' => $teamService->roleForKey($team, 'team-owner')->id,
            'category_id' => $teamIncomeCategory->id,
        ]);
        $personalAccount = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'name' => 'Personal Wallet',
            'currency' => 'VND',
            'opening_balance' => '0.000',
        ]);
        $personalCategory = Category::create([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'name' => 'Team Activity',
            'type' => 'expense',
        ]);
        $personalSubCategory = SubCategory::create([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'category_id' => $personalCategory->id,
            'name' => 'Team Payment',
        ]);
        $expense = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'account_id' => $teamAccount->id,
            'sub_category_id' => $teamExpenseSubCategory->id,
            'global_sub_category_id' => $teamExpenseSubCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Team Event',
            'amount' => '100.000',
            'transaction_date' => '2026-07-10',
        ]);
        $split = TeamTransactionSplit::create([
            'transaction_id' => $expense->id,
            'finance_scope_id' => $team->id,
            'member_user_id' => $member->id,
            'amount' => '100.000',
            'status' => TeamTransactionSplit::STATUS_PENDING,
            'created_by_user_id' => $owner->id,
        ]);
        $batch = TeamSettlementBatch::create([
            'finance_scope_id' => $team->id,
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'currency' => 'VND',
            'status' => TeamSettlementBatch::STATUS_CLOSED,
            'closed_by_user_id' => $owner->id,
            'closed_at' => now(),
        ]);
        $settlement = TeamMemberSettlement::create([
            'batch_id' => $batch->id,
            'finance_scope_id' => $team->id,
            'member_user_id' => $member->id,
            'amount_due' => '100.000',
            'amount_paid' => '0.000',
            'status' => TeamMemberSettlement::STATUS_OPEN,
        ]);
        $split->update([
            'status' => TeamTransactionSplit::STATUS_INCLUDED,
            'team_member_settlement_id' => $settlement->id,
        ]);

        return [
            'owner' => $owner,
            'member' => $member,
            'team' => $team,
            'batch' => $batch,
            'settlement' => $settlement,
            'paymentInput' => [
                'idempotency_key' => (string) Str::uuid(),
                'team_account_id' => $teamAccount->id,
                'team_sub_category_id' => $teamIncomeSubCategory->id,
                'personal_account_id' => $personalAccount->id,
                'personal_sub_category_id' => $personalSubCategory->id,
                'paid_at' => '2026-08-01',
            ],
        ];
    }
}
