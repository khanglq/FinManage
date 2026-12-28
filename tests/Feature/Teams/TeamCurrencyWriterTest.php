<?php

namespace Tests\Feature\Teams;

use App\Models\Account;
use App\Models\Category;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamFinanceSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Teams\TeamContributionService;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamTransactionSplitService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TeamCurrencyWriterTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_recorded_contribution_rejects_mixed_team_currency(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Mixed contribution']);
        $team->update(['currency_code' => null]); // Legacy mixed-currency data.
        foreach (['VND', 'USD'] as $currency) {
            $account = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
                'name' => $currency, 'opening_balance' => '0', 'currency' => $currency, 'is_active' => true]);
            if ($currency === 'VND') {
                $vnd = $account;
            }
        }
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'Contribution', 'type' => 'income', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id,
            'name' => 'Contribution', 'depth' => 1, 'path' => '/contribution/', 'is_active' => true]);
        $role = Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-owner')->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        TeamFinanceSetting::create(['finance_scope_id' => $team->id, 'default_contribution_account_id' => $vnd->id,
            'default_contribution_sub_category_id' => $leaf->id, 'updated_by_user_id' => $owner->id]);
        $key = (string) Str::uuid();

        try {
            app(TeamContributionService::class)->recordByTeam($owner, $team, [
                'idempotency_key' => $key, 'contributor_user_id' => $owner->id,
                'amount' => '100', 'contributed_at' => '2026-11-20',
            ]);
            $this->fail('Mixed Team currency must block contribution.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('team_id', $error->errors());
        }
        $this->assertDatabaseMissing('finance_operations', ['idempotency_key' => $key]);
    }

    public function test_direct_split_writer_rejects_mixed_team_currency(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Mixed split']);
        $team->update(['currency_code' => null]); // Legacy mixed-currency data.
        foreach (['VND', 'USD'] as $currency) {
            $account = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
                'name' => $currency, 'opening_balance' => '0', 'currency' => $currency]);
            if ($currency === 'VND') {
                $vnd = $account;
            }
        }
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id,
            'name' => 'Expense', 'depth' => 1, 'path' => '/expense/']);
        $expense = \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'account_id' => $vnd->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Source', 'amount' => '100', 'transaction_date' => '2026-11-20']);
        try {
            app(TeamTransactionSplitService::class)->replaceSplits($expense, ['enabled' => true, 'mode' => 'equal',
                'participant_ids' => [$owner->id]], $owner);
            $this->fail('Mixed Team currency must block direct split writing.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('transaction', $error->errors());
        }
        $this->assertSame(0, $expense->teamSplits()->count());
        $this->assertSame(0, $expense->teamSplitRevisions()->count());
    }
}
