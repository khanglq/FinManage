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

    public function test_contribution_reports_keep_currency_separate_across_teams(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $vndTeam = app(TeamScopeService::class)->createTeam($owner, ['name' => 'VND contribution']);
        $usdTeam = app(TeamScopeService::class)->createTeam($owner, ['name' => 'USD contribution']);
        app(TeamScopeService::class)->addAcceptedMember($vndTeam, $member, 'team-member');
        app(TeamScopeService::class)->addAcceptedMember($usdTeam, $member, 'team-member');
        $vnd = $this->account($vndTeam, $owner);
        $usd = $this->account($usdTeam, $owner);
        $usd->update(['currency' => 'USD']);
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

        $this->assertDatabaseCount('team_transaction_splits', 0);
        $this->assertDatabaseCount('team_settlement_batches', 0);
        $this->assertDatabaseCount('team_member_settlements', 0);
        $this->assertDatabaseCount('team_settlement_payments', 0);
    }

    private function account(FinanceScope $scope, User $creator): Account
    {
        return Account::query()->create([
            'created_by_user_id' => $creator->id,
            'finance_scope_id' => $scope->id,
            'name' => 'Cash '.uniqid(),
            'opening_balance' => '0.000',
            'type' => 'cash',
            'currency' => 'VND',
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
