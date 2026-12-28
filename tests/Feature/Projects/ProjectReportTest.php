<?php

namespace Tests\Feature\Projects;

use App\Enums\TransactionType;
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

class ProjectReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_budget_report_requires_budget_permission_limits_grants_and_rechecks_export(): void
    {
        $f = $this->fixture();
        foreach ([[$f['allowed'], '500'], [$f['blocked'], '50']] as [$sub, $amount]) {
            Budget::create(['created_by_user_id' => $f['user']->id, 'project_id' => $f['project']->id,
                'finance_scope_id' => $f['project']->finance_scope_id, 'sub_category_id' => $sub->id,
                'period_start' => '2026-07-01', 'amount' => $amount, 'currency_snapshot' => 'VND', 'is_active' => true]);
        }
        $url = '/projects/'.$f['project']->code.'/reports/budgets';
        $this->actingAs($f['user'])->get($url)->assertForbidden();
        $f['role']->givePermissionTo('budgets.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($f['user']->fresh())->get($url.'?period=2026-07')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/BudgetReport')->has('rows', 1)
                ->where('rows.0.amount', '500.000')->where('rows.0.used', '600.000')
                ->where('rows.0.remaining', '0.000')->where('rows.0.over_budget', '100.000')
                ->where('can_export', false));
        $this->get('/projects/'.$f['project']->code.'/budgets')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('budgets', 1)->where('budgets.0.used', '600.000'));
        $this->get($url.'?period=2026-08')->assertOk()->assertInertia(fn (Assert $page) => $page->has('rows', 0));
        $this->get($url.'/export')->assertForbidden();
        $f['role']->givePermissionTo('reports.export');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $csv = $this->actingAs($f['user']->fresh())->get($url.'/export?period=2026-07')->assertOk()->streamedContent();
        $this->assertStringContainsString('Project Sub', $csv);
        $this->assertStringContainsString('600.000', $csv);
        $this->assertStringNotContainsString('Blocked Project', $csv);
        $first = Transaction::where('name', 'Project common only')->firstOrFail();
        \Illuminate\Support\Facades\DB::table('transactions')->where('id', $first->id)->update(['currency_snapshot' => null]);
        $this->get($url.'?period=2026-07')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.progress_issue', 'missing_snapshot')->where('rows.0.used', null)->where('rows.0.over_budget', null));
        $unknownCsv = $this->get($url.'/export?period=2026-07')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('600.000', $unknownCsv);
        $response = $this->get($url.'/export')->assertOk();
        $f['role']->revokePermissionTo('budgets.view');
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('Revoked budget permission must prevent output.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    public function test_account_report_requires_account_permission_and_limits_movements_to_granted_categories(): void
    {
        $fixture = $this->fixture();
        $url = '/projects/'.$fixture['project']->code.'/reports/accounts';
        $this->actingAs($fixture['user'])->get($url)->assertForbidden();
        $fixture['role']->givePermissionTo('accounts.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($fixture['user']->fresh())->get($url.'?date_from=2026-07-01&date_to=2026-07-31')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/AccountReport')
                ->has('rows', 1)->where('rows.0.name', 'Project Wallet')->where('rows.0.expense_total', '600.000')
                ->where('rows.0.net_total', '-600.000')->where('can_export', false));
        $this->get($url.'/export')->assertForbidden();
        $fixture['role']->givePermissionTo('reports.export');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $csv = $this->actingAs($fixture['user']->fresh())->get($url.'/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('600.000', $csv);
        $this->assertStringNotContainsString('1000.000', $csv);
        $this->assertStringNotContainsString('Other Wallet', $csv);
        $response = $this->get($url.'/export')->assertOk();
        $fixture['role']->revokePermissionTo('accounts.view');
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

    public function test_project_transaction_reports_require_detail_permission_and_respect_grants(): void
    {
        $fixture = $this->fixture();
        $planned = Transaction::where('name', 'Project common only')->firstOrFail()->replicate();
        $planned->fill(['name' => 'Project planned', 'type' => 'upcoming_expense', 'status' => 'upcoming',
            'transaction_date' => null, 'due_date' => '2026-08-12']);
        $planned->save();
        $base = '/projects/'.$fixture['project']->code.'/reports';
        $this->actingAs($fixture['user'])->get($base.'/hub')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Projects/ReportHub')->where('can_view_transactions', false));
        $this->get($base.'/transactions/expense')->assertForbidden();
        $fixture['role']->givePermissionTo('transactions.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($fixture['user']->fresh())->get($base.'/transactions/expense')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/TransactionReport')
                ->where('report_key', 'expense')->has('items', 3)
                ->where('summary_by_currency.VND.expense_total', '600.000')->where('can_export', false)
                ->where('can_view_accounts', false)->where('items.0.account', null));
        $this->get($base.'/transactions/upcoming-expense?date_from=2026-08-01&date_to=2026-08-31')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('items', 1)->where('items.0.name', 'Project planned')
                ->where('summary_by_currency.VND.upcoming_expense_total', '100.000'));
        $this->get($base.'/transactions/all?type=expense&report_currency=VND')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('items', 4)->where('filters.type', 'expense')
                ->where('filters.report_currency', 'VND'));
        $this->get($base.'/transactions/all?type=expense&report_currency=USD')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('items', 0));
        $this->get($base.'/transactions/expense/export')->assertForbidden();
        $fixture['role']->givePermissionTo('reports.export');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $csv = $this->actingAs($fixture['user']->fresh())->get($base.'/transactions/expense/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('Project common only', $csv);
        $this->assertStringNotContainsString('Project blocked dual', $csv);
        $this->assertStringNotContainsString('Other project dual', $csv);
        $this->assertStringNotContainsString('Project Wallet', $csv);
        $this->get($base.'/transactions/invalid')->assertNotFound();
        $response = $this->get($base.'/transactions/expense/export')->assertOk();
        $fixture['role']->revokePermissionTo('transactions.view');
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('Revoked detail permission must prevent any output.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    public function test_monthly_report_respects_project_grants_and_planned_due_dates(): void
    {
        $fixture = $this->fixture();
        $original = Transaction::where('name', 'Project common only')->firstOrFail();

        $planned = $original->replicate();
        $planned->fill(['name' => 'July planned', 'type' => 'upcoming_expense', 'status' => 'upcoming',
            'amount' => '50', 'transaction_date' => null, 'due_date' => '2026-07-11']);
        $planned->save();

        $august = $original->replicate();
        $august->fill(['name' => 'August actual', 'amount' => '30', 'transaction_date' => '2026-08-10']);
        $august->save();

        $hidden = Transaction::where('name', 'Project blocked dual')->firstOrFail()->replicate();
        $hidden->fill(['name' => 'Hidden August', 'amount' => '9999', 'transaction_date' => '2026-08-10']);
        $hidden->save();

        $url = '/projects/'.$fixture['project']->code.'/reports';
        $this->actingAs($fixture['user'])->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('monthly_rows', 2)
                ->where('monthly_rows.0.month', '2026-07')
                ->where('monthly_rows.0.expense_total', '600.000')
                ->where('monthly_rows.0.upcoming_expense_total', '50.000')
                ->where('monthly_rows.1.month', '2026-08')
                ->where('monthly_rows.1.expense_total', '30.000'));

        $this->get($url.'?date_from=2026-08-01&date_to=2026-08-31')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('monthly_rows', 1)
                ->where('monthly_rows.0.month', '2026-08')
                ->where('monthly_rows.0.expense_total', '30.000'));

        foreach (['monthly', 'income-vs-expense', 'categories'] as $view) {
            $this->get($url.'/analysis/'.$view.'?date_from=2026-08-01&date_to=2026-08-31')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('Projects/Reports')
                    ->where('report_view', $view)->where('can_view_transactions', false)
                    ->has('monthly_rows', 1)->where('monthly_rows.0.expense_total', '30.000'));
        }
        $this->get($url.'/analysis/invalid')->assertNotFound();
        $this->get($url.'/export?report_section=monthly')->assertForbidden();
        $fixture['role']->givePermissionTo('reports.export');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $monthlyCsv = $this->actingAs($fixture['user']->fresh())->get($url.'/export?report_section=monthly')->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-07', $monthlyCsv);
        $this->assertStringContainsString('50.000', $monthlyCsv);
        $this->assertStringContainsString('VND,3', $monthlyCsv);
        $this->assertStringContainsString('2026-08', $monthlyCsv);
        $this->assertStringNotContainsString('9999', $monthlyCsv);
        $actualCsv = $this->get($url.'/export?report_section=income-vs-expense')->assertOk()->streamedContent();
        $this->assertStringContainsString('600.000', $actualCsv);
        $this->assertStringNotContainsString('50.000', $actualCsv);
    }

    public function test_report_separates_planned_amounts_and_filters_them_by_due_date(): void
    {
        $fixture = $this->fixture();
        $original = Transaction::where('name', 'Project common only')->firstOrFail();
        $planned = $original->replicate();
        $planned->name = 'Planned inside period';
        $planned->type = 'upcoming_expense';
        $planned->status = 'upcoming';
        $planned->amount = '50';
        $planned->transaction_date = null;
        $planned->due_date = '2026-07-11';
        $planned->save();
        $blocked = Transaction::where('name', 'Project blocked dual')->firstOrFail()->replicate();
        $blocked->name = 'Planned blocked';
        $blocked->type = 'upcoming_expense';
        $blocked->status = 'upcoming';
        $blocked->transaction_date = null;
        $blocked->due_date = '2026-07-11';
        $blocked->save();

        $url = '/projects/'.$fixture['project']->code.'/reports?date_from=2026-07-11&date_to=2026-07-11';
        $this->actingAs($fixture['user'])->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.expense_total', '0.000')
                ->where('summary.upcoming_expense_total', '50.000')
                ->where('summary.transactions_count', 0)
                ->where('project_category_rows.0.upcoming_expense_total', '50.000')
                ->where('can_export', false));
    }

    public function test_report_export_requires_export_permission_and_respects_category_grants(): void
    {
        $fixture = $this->fixture();
        $url = '/projects/'.$fixture['project']->code.'/reports/export';
        $this->actingAs($fixture['user'])->get($url)->assertForbidden();
        $fixture['role']->givePermissionTo('reports.export');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $csv = $this->actingAs($fixture['user']->fresh())->get($url)->assertOk()->streamedContent();
        $this->assertStringContainsString('Project Sub', $csv);
        $this->assertStringContainsString('600.000', $csv);
        $this->assertStringNotContainsString('Blocked Project', $csv);
        $this->assertStringNotContainsString('Other Project', $csv);
        $this->assertStringNotContainsString('Project common only', $csv);
        $fixture['allowed']->update(['name' => '=malicious']);
        $csv = $this->actingAs($fixture['user']->fresh())->get($url)->assertOk()->streamedContent();
        $this->assertStringContainsString("'=malicious", $csv);
    }

    public function test_report_export_rechecks_permission_and_category_grants_before_streaming(): void
    {
        $fixture = $this->fixture();
        $fixture['role']->givePermissionTo('reports.export');
        $url = '/projects/'.$fixture['project']->code.'/reports/export';
        $response = $this->actingAs($fixture['user']->fresh())->get($url)->assertOk();
        $fixture['role']->revokePermissionTo('reports.export');
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('Revoked export permission must prevent any output.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }

        $fixture['role']->givePermissionTo('reports.export');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $response = $this->actingAs($fixture['user']->fresh())->get($url)->assertOk();
        app(RolePermissionService::class)->syncCategoryScope($fixture['role'], []);
        $this->assertStringNotContainsString('Project Sub', $response->streamedContent());
    }

    public function test_filters_are_scoped_to_the_project_and_current_grants(): void
    {
        $fixture = $this->fixture();
        $url = '/projects/'.$fixture['project']->code.'/reports';
        $this->actingAs($fixture['user'])->get($url)
            ->assertInertia(fn (Assert $page) => $page->has('sub_categories', 1)
                ->where('sub_categories.0.id', $fixture['allowed']->id)->has('accounts', 0));
        $this->actingAs($fixture['user'])->get($url.'?sub_category_id='.$fixture['blocked']->id)
            ->assertSessionHasErrors('sub_category_id');
        $this->actingAs($fixture['user'])->get($url.'?account_id='.$fixture['account']->id)
            ->assertSessionHasErrors('account_id');
        $fixture['role']->givePermissionTo('accounts.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($fixture['user']->fresh())->get($url.'?account_id='.$fixture['account']->id.'&sub_category_id='.$fixture['allowed']->id)
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('summary.expense_total', '600.000')->has('accounts', 1));
        $fixture['role']->givePermissionTo('reports.export');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $csv = $this->actingAs($fixture['user']->fresh())->get($url.'/export?account_id='.$fixture['account']->id)
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('600.000', $csv);
    }

    public function test_empty_report_uses_project_currency(): void
    {
        $fixture = $this->fixture();
        $fixture['project']->financeScope->update(['currency_code' => 'USD']);
        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/reports?date_from=2027-01-01')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('summary_by_currency.USD.expense_total', '0.000')
                ->missing('summary_by_currency.VND')->has('monthly_rows', 0));
    }

    public function test_report_export_discloses_unknown_currency_without_adding_it_to_totals(): void
    {
        $fixture = $this->fixture();
        $fixture['role']->givePermissionTo('reports.export');
        $transaction = Transaction::where('name', 'Project common only')->firstOrFail();
        \Illuminate\Support\Facades\DB::table('transactions')->where('id', $transaction->id)->update(['currency_snapshot' => null]);
        $url = '/projects/'.$fixture['project']->code.'/reports';
        $this->actingAs($fixture['user']->fresh())->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('unknown_currency_count', 1)
                ->where('summary_by_currency.VND.expense_total', '500.000'));
        $csv = $this->actingAs($fixture['user']->fresh())->get($url.'/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('UNKNOWN', $csv);
        $this->assertStringContainsString('500.000', $csv);
        $this->assertStringNotContainsString('600.000', $csv);
    }

    public function test_project_report_filters_transactions_by_project_local_date(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($fixture['user'])
            ->get('/projects/'.$fixture['project']->code.'/reports?date_from=2026-07-11&date_to=2026-07-11')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.date_from', '2026-07-11')
                ->where('filters.date_to', '2026-07-11')
                ->where('summary.transactions_count', 0));

        $this->actingAs($fixture['user'])
            ->get('/projects/'.$fixture['project']->code.'/reports?date_from=2026-07-10&date_to=2026-07-10')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.transactions_count', 3)
                ->where('summary.expense_total', '600.000'));

        $this->actingAs($fixture['user'])
            ->get('/projects/'.$fixture['project']->code.'/reports?date_to=2026-07-10')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.transactions_count', 3));
    }

    public function test_project_report_rejects_invalid_date_ranges(): void
    {
        $fixture = $this->fixture();
        $url = '/projects/'.$fixture['project']->code.'/reports';

        $this->actingAs($fixture['user'])->from($url)
            ->get($url.'?date_from=2026-07-12&date_to=2026-07-11')
            ->assertSessionHasErrors('date_to');
        $this->actingAs($fixture['user'])->from($url)
            ->get($url.'?date_from=not-a-date')
            ->assertSessionHasErrors('date_from');
    }

    public function test_report_labels_follow_the_local_category(): void
    {
        $fixture = $this->fixture();
        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/reports')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('project_category_rows', 1)
                ->where('project_category_rows.0.sub_category', 'Project Sub')
                ->where('project_category_rows.0.expense_total', '600.000'));
    }

    public function test_project_report_does_not_combine_different_currencies(): void
    {
        $fixture = $this->fixture();
        $original = Transaction::where('name', 'Project common only')->firstOrFail();
        $fixture['project']->financeScope->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usd = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'Dollar wallet', 'opening_balance' => '0', 'currency' => 'USD']);
        $entry = $original->replicate();
        $entry->account_id = $usd->id;
        $entry->name = 'USD project expense';
        $entry->amount = '5.25';
        \Tests\Support\LegacyCurrencyFixture::saveTransaction($entry);
        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/reports')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('summary', null)->has('summary_by_currency', 2)
                ->where('summary_by_currency.VND.expense_total', '600.000')
                ->where('summary_by_currency.USD.expense_total', '5.250')
                ->has('monthly_rows', 2)
                ->where('monthly_rows.0.currency', 'USD')
                ->where('monthly_rows.0.expense_total', '5.250')
                ->where('monthly_rows.1.currency', 'VND')
                ->where('monthly_rows.1.expense_total', '600.000')
                ->missing('common_category_rows'));
    }

    public function test_project_report_excludes_unsettled_and_voided_entries(): void
    {
        $fixture = $this->fixture();
        $original = Transaction::where('name', 'Project common only')->firstOrFail();
        foreach ([['pending', 'expense'], ['rejected', 'expense'], ['upcoming', 'upcoming_expense']] as [$status, $type]) {
            $entry = $original->replicate();
            $entry->name = 'Ignored '.$status;
            $entry->amount = '1000';
            $entry->status = $status;
            $entry->type = $type;
            $entry->save();
        }
        $voided = $original->replicate();
        $voided->name = 'Ignored voided';
        $voided->amount = '1000';
        $voided->save();
        $voided->delete();
        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/reports')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('summary.expense_total', '600.000')->where('summary.transactions_count', 3)
                ->missing('common_category_rows'));
    }

    public function test_project_report_uses_selected_project_and_local_category_scope(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/reports")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Reports')
                ->where('project.id', $fixture['project']->id)
                ->where('summary.expense_total', '600.000')
                ->where('summary.transactions_count', 3)
                ->has('project_category_rows', 1)
                ->where('project_category_rows.0.sub_category', 'Project Sub')
                ->where('project_category_rows.0.expense_total', '600.000')
                ->where('project_category_rows.0.transactions_count', 3)
                ->missing('common_category_rows'));
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $otherProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $role = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-report-viewer',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo('reports.categories.view');
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);

        [, $projectSub] = $this->categoryTree('Project', $project);
        [, $blockedProjectSub] = $this->categoryTree('Blocked Project', $project);
        [, $otherProjectSub] = $this->categoryTree('Other Project', $otherProject);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $projectSub->id],
        ]);

        $projectAccount = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $user->id, 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'Project Wallet', 'currency' => 'VND']);
        $otherProjectAccount = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $user->id, 'project_id' => $otherProject->id, 'finance_scope_id' => $otherProject->finance_scope_id, 'name' => 'Other Wallet']);

        $this->transaction($user, $projectAccount, $project, 'Project common only', '100.000', $projectSub);
        $this->transaction($user, $projectAccount, $project, 'Project project only', '200.000', $projectSub);
        $this->transaction($user, $projectAccount, $project, 'Project dual', '300.000', $projectSub);
        $this->transaction($user, $projectAccount, $project, 'Project blocked dual', '400.000', $blockedProjectSub);
        $this->transaction($user, $otherProjectAccount, $otherProject, 'Other project dual', '500.000', $otherProjectSub);

        return [
            'user' => $user,
            'project' => $project,
            'role' => $role,
            'allowed' => $projectSub,
            'blocked' => $blockedProjectSub,
            'account' => $projectAccount,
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
            'name' => "{$name} Category",
            'type' => 'expense',
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $category->finance_scope_id,
            'category_id' => $category->id,
            'name' => "{$name} Sub",
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return [$category, $subCategory];
    }

    private function transaction(
        User $user,
        Account $account,
        Project $project,
        string $name,
        string $amount,
        SubCategory $projectSubCategory,
    ): Transaction {
        return \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $projectSubCategory->id,
            'global_sub_category_id' => null,
            'project_sub_category_id' => $projectSubCategory->id,
            'type' => TransactionType::Expense->value,
            'status' => 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => '2026-07-10',
        ]);
    }
}
