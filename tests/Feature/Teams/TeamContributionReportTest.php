<?php

namespace Tests\Feature\Teams;

use App\Enums\FinanceScopeType;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamContributionService;
use App\Services\Teams\TeamContributionSettingService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamContributionReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_report_does_not_read_a_scope_during_conversion(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team fenced report']);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => 'team-report-in-progress', 'run_type' => 'timezone_change', 'status' => 'applying',
            'rule_version' => 'timezone-1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
        $this->actingAs($owner)->get("/teams/{$team->code}/reports")->assertStatus(409);
        $this->actingAs($other)->get("/teams/{$team->code}/reports")->assertNotFound();
    }

    public function test_team_accounts_and_transactions_do_not_read_during_conversion(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team fenced accounts']);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => 'team-finance-read-in-progress', 'run_type' => 'timezone_change', 'status' => 'applying',
            'rule_version' => 'timezone-1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
        foreach (['accounts', 'transactions'] as $page) {
            $this->actingAs($owner)->get("/teams/{$team->code}/{$page}")->assertStatus(409);
        }
    }

    public function test_team_dashboard_contributions_and_settlements_do_not_read_during_conversion(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team fenced pages']);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => 'team-workspace-read-in-progress', 'run_type' => 'timezone_change', 'status' => 'applying',
            'rule_version' => 'timezone-1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
        foreach (['', '/contributions', '/settlements'] as $suffix) {
            $this->actingAs($owner)->get("/teams/{$team->code}{$suffix}")->assertStatus(409);
        }
    }

    public function test_contribution_reports_keep_currency_separate_across_teams(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $vndTeam = app(TeamScopeService::class)->createTeam($owner, ['name' => 'VND contribution']);
        $usdTeam = app(TeamScopeService::class)->createTeam($owner, ['name' => 'USD contribution', 'currency' => 'USD']);
        app(TeamScopeService::class)->addAcceptedMember($vndTeam, $member, 'team-member');
        app(TeamScopeService::class)->addAcceptedMember($usdTeam, $member, 'team-member');
        $vnd = $this->account($vndTeam, $owner);
        $usd = $this->account($usdTeam, $owner);
        foreach ([[$vndTeam, $vnd, '100'], [$usdTeam, $usd, '5.25']] as [$team, $account, $amount]) {
            $category = $this->subCategory($team, 'income');
            app(TeamContributionSettingService::class)->update($team, $owner, $account->id, $category->id);
            app(TeamContributionService::class)->recordByTeam($owner, $team, [
                'idempotency_key' => (string) Str::uuid(), 'contributor_user_id' => $member->id,
                'team_account_id' => $account->id, 'team_sub_category_id' => $category->id,
                'amount' => $amount, 'contributed_at' => '2026-07-06',
            ]);
        }

        $this->actingAs($owner)->get("/teams/{$vndTeam->code}/reports")
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('contribution_summary_by_currency.VND.total_amount', '100.000')
                ->missing('contribution_summary_by_currency.USD'));
        $this->get("/teams/{$usdTeam->code}/reports")
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('contribution_summary_by_currency.USD.total_amount', '5.250')
                ->missing('contribution_summary_by_currency.VND'));
        $this->get("/teams/{$usdTeam->code}/contributions")
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('contributions.data.0.currency', 'USD')->has('contributions.data', 1));
        $this->actingAs($member)->get('/personal/finance/contributions')
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('contributions.data.0.currency', 'USD')
                ->where('contributions.data.1.currency', 'VND'));
    }

    public function test_detailed_contributions_group_separately_by_member_and_month(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $first = User::factory()->create(['name' => 'First member', 'status' => 'active']);
        $second = User::factory()->create(['name' => 'Second member', 'status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Grouped contribution']);
        foreach ([$first, $second] as $member) app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');
        $account = $this->account($team, $owner);
        $category = $this->subCategory($team, 'income');
        app(TeamContributionSettingService::class)->update($team, $owner, $account->id, $category->id);
        foreach ([[$first, '2026-07-01', '10'], [$first, '2026-08-01', '20'], [$second, '2026-07-01', '30']] as [$member, $date, $amount]) {
            app(TeamContributionService::class)->recordByTeam($owner, $team, [
                'idempotency_key' => (string) Str::uuid(), 'contributor_user_id' => $member->id,
                'team_account_id' => $account->id, 'team_sub_category_id' => $category->id,
                'amount' => $amount, 'contributed_at' => $date,
            ]);
        }
        $this->actingAs($owner)->get("/teams/{$team->code}/reports/contributions")
            ->assertOk()->assertInertia(fn (Assert $page): Assert => $page->has('rows', 3)
                ->where('rows.0.contributor', 'First member')->where('rows.0.month', '2026-07')->where('rows.0.total_amount', '10.000')
                ->where('rows.1.month', '2026-08')->where('rows.1.total_amount', '20.000')
                ->where('rows.2.contributor', 'Second member')->where('rows.2.total_amount', '30.000'));
        \App\Models\Transaction::query()->where('finance_scope_id', $team->id)->where('amount', '30.000')->update(['currency_snapshot' => null]);
        $this->get("/teams/{$team->code}/reports/contributions")
            ->assertOk()->assertInertia(fn (Assert $page): Assert => $page->where('rows.2.currency', 'UNKNOWN')
                ->where('rows.2.total_amount', null)->where('rows.2.total_count', 1));
        $csv = $this->get("/teams/{$team->code}/reports/contributions/detail/export")->assertOk()->streamedContent();
        $this->assertStringContainsString('UNKNOWN,,,,,', $csv);
    }

    public function test_detailed_contributions_respect_category_grants_and_do_not_expose_personal_leg(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Contribution grants']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');
        $account = $this->account($team, $owner);
        $visible = $this->subCategory($team, 'income');
        $hiddenCategory = Category::create(['finance_scope_id' => $team->id, 'name' => 'Hidden', 'type' => 'income', 'is_active' => true]);
        $hidden = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $hiddenCategory->id, 'name' => 'Hidden leaf', 'is_active' => true, 'depth' => 0, 'path' => '/']);
        $ownerRole = app(TeamScopeService::class)->roleForKey($team, 'team-owner');
        RoleCategoryPermission::create(['role_id' => $ownerRole->id, 'category_id' => $hiddenCategory->id]);
        app(TeamContributionSettingService::class)->update($team, $owner, $account->id, $visible->id);
        foreach ([[$visible, '10'], [$hidden, '99']] as [$category, $amount]) {
            app(TeamContributionService::class)->recordByTeam($owner, $team, [
                'idempotency_key' => (string) Str::uuid(), 'contributor_user_id' => $member->id,
                'team_account_id' => $account->id, 'team_sub_category_id' => $category->id,
                'amount' => $amount, 'contributed_at' => '2026-07-01',
            ]);
        }
        $memberRole = app(TeamScopeService::class)->roleForKey($team, 'team-member');
        $memberRole->givePermissionTo('reports.export');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $url = "/teams/{$team->code}/reports/contributions";
        $this->actingAs($member->fresh())->get($url)->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->has('rows', 1)->where('rows.0.total_amount', '10.000')->missing('rows.0.personal_account'));
        $csv = $this->get($url.'/detail/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('10.000', $csv);
        $this->assertStringNotContainsString('99.000', $csv);
    }

    public function test_contribution_reports_do_not_double_count_or_mutate_settlement_data(): void
    {
        $this->seed(PermissionSeeder::class);

        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Report Team']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');
        $teamAccount = $this->account($team, $owner);
        $teamIncome = $this->subCategory($team, 'income');
        app(TeamContributionSettingService::class)->update($team, $owner, $teamAccount->id, $teamIncome->id);
        $personalScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $personalAccount = $this->account($personalScope, $member);
        $personalExpense = $this->subCategory($personalScope, 'expense');

        $operation = app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id,
            'amount' => '100.000',
            'contributed_at' => '2026-07-06',
        ]);

        $this->actingAs($owner)
            ->get("/teams/{$team->code}/reports")
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('summary.income_total', '0.000')
                ->where('contribution_summary.total_amount', '100.000')
                ->where('contribution_summary.pending_amount', '100.000')
                ->where('contribution_summary.confirmed_amount', '0.000')
                ->where('contribution_summary.total_count', 1));

        $this->get("/teams/{$team->code}/reports?contribution_date_from=2026-07-01&contribution_date_to=2026-07-31&contribution_status=pending_confirmation")
            ->assertOk()->assertInertia(fn (Assert $page): Assert => $page
                ->where('contribution_summary.pending_amount', '100.000')
                ->where('contribution_summary.confirmed_amount', '0.000')
                ->where('contribution_filters.contribution_status', 'pending_confirmation'));
        $csv = $this->get("/teams/{$team->code}/reports/contributions/export?contribution_status=pending_confirmation")
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('100.000', $csv);

        $ownerRole = app(TeamScopeService::class)->roleForKey($team, 'team-owner');
        $response = $this->get("/teams/{$team->code}/reports/contributions/export")->assertOk();
        $detailResponse = $this->get("/teams/{$team->code}/reports/contributions/detail/export")->assertOk();
        $ownerRole->revokePermissionTo('teams.contributions.view');
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('Revoked contribution permission must prevent output.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
        $level = ob_get_level();
        try {
            $detailResponse->streamedContent();
            $this->fail('Revoked contribution permission must prevent detail output.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
        $ownerRole->givePermissionTo('teams.contributions.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $memberRole = app(TeamScopeService::class)->roleForKey($team, 'team-member');
        $memberRole->givePermissionTo('reports.export');
        $memberRole->revokePermissionTo('teams.contributions.view');
        $this->actingAs($member->fresh())->get("/teams/{$team->code}/reports/contributions/export")->assertForbidden();
        $this->get("/teams/{$team->code}/reports/hub")->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page->where('can_view_contributions', false));
        $this->get("/teams/{$team->code}/reports/contributions")->assertForbidden();
        $this->get("/teams/{$team->code}/reports/contributions/detail/export")->assertForbidden();
        $this->get("/teams/{$team->code}/reports")->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->where('can_view_contributions', false)->where('contribution_summary_by_currency', []));

        $this->actingAs($member)
            ->get('/personal/finance/reports')
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('summary.expense_total', '100.000'));

        app(TeamContributionService::class)->confirm($owner, $team, $operation);
        app(TeamContributionService::class)->recordByTeam($owner, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'contributor_user_id' => $member->id,
            'amount' => '50.000',
            'contributed_at' => '2026-07-07',
        ]);

        $this->actingAs($owner)
            ->get("/teams/{$team->code}/reports")
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('summary.income_total', '150.000')
                ->where('summary.transaction_count', 2)
                ->where('contribution_summary.total_amount', '150.000')
                ->where('contribution_summary.confirmed_amount', '150.000')
                ->where('contribution_summary.pending_amount', '0.000')
                ->where('contribution_summary.member_personal_amount', '100.000')
                ->where('contribution_summary.team_recorded_amount', '50.000')
                ->where('contribution_summary.total_count', 2));

        $this->get("/teams/{$team->code}/reports?contribution_date_from=2026-07-07&contribution_date_to=2026-07-07&contribution_status=confirmed")
            ->assertOk()->assertInertia(fn (Assert $page): Assert => $page
                ->where('contribution_summary.confirmed_amount', '50.000')
                ->where('contribution_summary.total_count', 1));
        $csv = $this->get("/teams/{$team->code}/reports/contributions/export?contribution_date_from=2026-07-07&contribution_date_to=2026-07-07&contribution_status=confirmed")
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('50.000', $csv);
        $this->assertStringNotContainsString('100.000', $csv);
        $this->get("/teams/{$team->code}/reports?date_from=2026-07-07&date_to=2026-07-07&contribution_date_from=2026-07-06&contribution_date_to=2026-07-06")
            ->assertOk()->assertInertia(fn (Assert $page): Assert => $page
                ->where('summary.income_total', '50.000')->where('contribution_summary.confirmed_amount', '100.000'));

        $rejected = app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id, 'amount' => '25.000', 'contributed_at' => '2026-07-08',
        ]);
        app(TeamContributionService::class)->reject($owner, $team, $rejected, 'Test rejection');
        $this->actingAs($owner)->get("/teams/{$team->code}/reports?contribution_status=rejected")
            ->assertOk()->assertInertia(fn (Assert $page): Assert => $page
                ->where('summary.income_total', '150.000')->where('contribution_summary.rejected_amount', '25.000')
                ->where('contribution_summary.confirmed_amount', '0.000')->where('contribution_summary.total_count', 1));
        $csv = $this->get("/teams/{$team->code}/reports/contributions/export?contribution_status=rejected")->assertOk()->streamedContent();
        $this->assertStringContainsString('25.000', $csv);
        $this->assertStringNotContainsString('150.000', $csv);
        $this->get("/teams/{$team->code}/reports/contributions")
            ->assertOk()->assertInertia(fn (Assert $page): Assert => $page->component('Teams/ContributionReport')
                ->has('rows', 1)->where('rows.0.month', '2026-07')->where('rows.0.contributor', $member->name)
                ->where('rows.0.total_amount', '175.000')->where('rows.0.confirmed_amount', '150.000')
                ->where('rows.0.rejected_amount', '25.000')->where('rows.0.total_count', 3));
        $csv = $this->get("/teams/{$team->code}/reports/contributions/detail/export?contribution_status=rejected")->assertOk()->streamedContent();
        $this->assertStringContainsString('25.000', $csv);
        $this->assertStringNotContainsString('150.000', $csv);
        $this->get("/teams/{$team->code}/reports?contribution_date_from=2026-07-09&contribution_date_to=2026-07-08")
            ->assertSessionHasErrors('contribution_date_to');

        foreach (['team_transaction_splits', 'team_settlement_batches', 'team_member_settlements', 'team_settlement_payments'] as $table) {
            $this->assertSame(0, \Illuminate\Support\Facades\DB::table($table)->where('finance_scope_id', $team->id)->count());
        }
    }

    private function account(FinanceScope $scope, User $creator): Account
    {
        return Account::query()->create([
            'created_by_user_id' => $creator->id,
            'finance_scope_id' => $scope->id,
            'name' => 'Cash '.uniqid(),
            'opening_balance' => '0.000',
            'type' => 'cash',
            'currency' => $scope->currency_code,
            'is_active' => true,
        ]);
    }

    private function subCategory(FinanceScope $scope, string $type): SubCategory
    {
        $category = Category::query()->create([
            'finance_scope_id' => $scope->id,
            'name' => ucfirst($type).' Category '.uniqid(),
            'type' => $type,
            'is_active' => true,
        ]);

        if ($scope->type === FinanceScopeType::Team) {
            Role::query()->where('finance_scope_id', $scope->id)->get()->each(
                fn ($role) => RoleCategoryPermission::query()->firstOrCreate([
                    'role_id' => $role->id, 'category_id' => $category->id,
                ]),
            );
        }

        return SubCategory::query()->create([
            'finance_scope_id' => $scope->id,
            'category_id' => $category->id,
            'depth' => 0,
            'path' => '/',
            'name' => ucfirst($type).' Sub '.uniqid(),
            'is_active' => true,
        ]);
    }
}
