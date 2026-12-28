<?php

namespace Tests\Feature\Teams;

use App\Models\Account;
use App\Models\Category;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamFinanceManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_accounts_reject_a_second_currency(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'One currency']);
        $this->actingAs($owner)->postJson("/teams/{$team->code}/accounts", [
            'name' => 'First wallet', 'opening_balance' => '0', 'currency' => 'VND',
        ])->assertRedirect();
        $this->postJson("/teams/{$team->code}/accounts", [
            'name' => 'Second wallet', 'opening_balance' => '0', 'currency' => 'USD',
        ])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->assertDatabaseMissing('accounts', ['finance_scope_id' => $team->id, 'name' => 'Second wallet']);
        $this->postJson("/teams/{$team->code}/accounts", [
            'name' => 'Same currency', 'opening_balance' => '0', 'currency' => 'VND',
        ])->assertRedirect();
        $sameCurrency = Account::where('finance_scope_id', $team->id)->where('name', 'Same currency')->firstOrFail();
        $this->putJson("/teams/{$team->code}/accounts/{$sameCurrency->id}", [
            'name' => 'Same currency', 'opening_balance' => '0', 'currency' => 'USD',
        ])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->assertSame('VND', $sameCurrency->fresh()->currency);
    }

    public function test_team_overview_exposes_operational_dashboard_summary(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Finance Team']);
        $account = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Wallet',
            'opening_balance' => '100.000',
            'currency' => 'VND',
        ]);
        $category = Category::create([
            'finance_scope_id' => $team->id,
            'name' => 'Team Operations',
            'type' => 'income',
        ]);
        $subCategory = SubCategory::create([
            'finance_scope_id' => $team->id,
            'category_id' => $category->id,
            'name' => 'Fund',
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);
        $ownerRole = Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-owner')->firstOrFail();
        RoleCategoryPermission::query()->firstOrCreate([
            'role_id' => $ownerRole->id, 'category_id' => $category->id,
        ]);
        \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'income',
            'status' => 'settled',
            'name' => 'Contribution',
            'amount' => '50.000',
            'transaction_date' => '2026-07-06',
        ]);
        \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Court',
            'amount' => '20.000',
            'transaction_date' => '2026-07-06',
        ]);

        $this->actingAs($owner)
            ->get("/teams/{$team->code}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Teams/Show')
                ->where('summary.member_count', 1)
                ->where('summary.account_total', 1)
                ->where('summary.transaction_total', 2)
                ->where('summary.balance', '130.000')
                ->where('shortcuts.transactions', "/teams/{$team->code}/transactions")
                ->where('shortcuts.contributions', "/teams/{$team->code}/contributions")
                ->where('shortcuts.settlements', "/teams/{$team->code}/settlements"));

        $team->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usd = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'USD wallet', 'opening_balance' => '20', 'currency' => 'USD']);
        foreach ([['settled', '5.25'], ['pending_confirmation', '10']] as [$status, $amount]) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
                'account_id' => $usd->id, 'sub_category_id' => $subCategory->id,
                'type' => 'expense', 'status' => $status, 'name' => $status, 'amount' => $amount,
                'transaction_date' => '2026-07-06']);
        }
        $this->get("/teams/{$team->code}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.balance', null)
            ->where('balance_by_currency.VND', '130.000')
            ->where('balance_by_currency.USD', '14.750'));
    }

    public function test_team_owner_can_manage_scoped_accounts_categories_and_transactions_with_optional_splits(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $teamService = app(TeamScopeService::class);
        $team = $teamService->createTeam($owner, ['name' => 'Finance Team']);
        $teamService->addAcceptedMember($team, $member);

        $this->actingAs($owner)->post("/teams/{$team->code}/accounts", [
            'finance_scope_id' => 999999,
            'name' => 'Team Wallet',
            'opening_balance' => '100.000',
            'currency' => 'VND',
            'is_active' => true,
        ])->assertRedirect();
        $account = Account::query()->where('finance_scope_id', $team->id)->where('name', 'Team Wallet')->firstOrFail();
        $this->assertSame($team->id, $account->finance_scope_id);

        $this->actingAs($owner)->post("/teams/{$team->code}/categories", [
            'finance_scope_id' => 999999,
            'name' => 'Hoạt động',
            'type' => 'expense',
            'is_active' => true,
        ])->assertRedirect();
        $category = Category::query()->where('finance_scope_id', $team->id)->where('name', 'Hoạt động')->firstOrFail();
        $this->assertSame($team->id, $category->finance_scope_id);

        $this->actingAs($owner)->post("/teams/{$team->code}/sub-categories", [
            'category_id' => $category->id,
            'name' => 'Thuê sân',
            'is_active' => true,
        ])->assertRedirect();
        $subCategory = SubCategory::query()->where('finance_scope_id', $team->id)->where('name', 'Thuê sân')->firstOrFail();
        $this->assertSame($team->id, $subCategory->finance_scope_id);

        $this->actingAs($owner)->post("/teams/{$team->code}/transactions", [
            'finance_scope_id' => 999999,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'name' => 'Chi phí có split',
            'amount' => '90.000',
            'transaction_date' => '2026-07-06',
            'splits_enabled' => true,
            'split_mode' => 'equal',
            'participant_ids' => [$owner->id, $member->id],
        ])->assertRedirect();

        $splitTransaction = Transaction::query()->where('finance_scope_id', $team->id)->where('name', 'Chi phí có split')->firstOrFail();
        $this->assertSame($team->id, $splitTransaction->finance_scope_id);
        $this->assertSame(['45.000', '45.000'], $splitTransaction->teamSplits()->orderBy('id')->pluck('amount')->all());

        $this->actingAs($owner)->post("/teams/{$team->code}/transactions", [
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'name' => 'Chi phí không split',
            'amount' => '10.000',
            'transaction_date' => '2026-07-06',
            'splits_enabled' => false,
        ])->assertRedirect();

        $plainTransaction = Transaction::query()->where('finance_scope_id', $team->id)->where('name', 'Chi phí không split')->firstOrFail();
        $this->assertSame(0, $plainTransaction->teamSplits()->count());
        $this->assertSame(2, Transaction::query()->where('finance_scope_id', $team->id)->count());
        $this->assertSame(2, TeamTransactionSplit::query()->where('finance_scope_id', $team->id)->count());
    }

    public function test_team_finance_pages_are_scope_isolated_and_member_cannot_mutate(): void
    {
        $this->seed(PermissionSeeder::class);
        $ownerA = User::factory()->create(['status' => 'active']);
        $ownerB = User::factory()->create(['status' => 'active']);
        $memberA = User::factory()->create(['status' => 'active']);
        $teamService = app(TeamScopeService::class);
        $teamA = $teamService->createTeam($ownerA, ['name' => 'Team A']);
        $teamB = $teamService->createTeam($ownerB, ['name' => 'Team B']);
        $teamService->addAcceptedMember($teamA, $memberA);
        \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $ownerA->id,
            'finance_scope_id' => $teamA->id,
            'name' => 'Wallet A',
            'opening_balance' => '0.000',
        ]);
        \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $ownerB->id,
            'finance_scope_id' => $teamB->id,
            'name' => 'Wallet B',
            'opening_balance' => '0.000',
        ]);

        $this->actingAs($memberA)->get("/teams/{$teamA->code}/accounts")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Teams/Accounts')
                ->has('accounts', 1)
                ->where('accounts.0.name', 'Wallet A'));

        $this->actingAs($memberA)->post("/teams/{$teamA->code}/accounts", [
            'name' => 'Unauthorized Wallet',
            'opening_balance' => '0.000',
        ])->assertForbidden();

        $this->actingAs($memberA)->get("/teams/{$teamB->code}/accounts")
            ->assertNotFound();
    }
}
