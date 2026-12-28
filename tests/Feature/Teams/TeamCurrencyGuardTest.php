<?php

namespace Tests\Feature\Teams;

use App\Models\Account;
use App\Models\Category;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TeamCurrencyGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_account_form_defaults_to_the_existing_team_currency(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'USD default', 'currency' => 'USD']);
        $base = "/teams/{$team->code}/accounts";
        $this->actingAs($owner)->post($base, ['name' => 'First USD', 'opening_balance' => '0', 'currency' => 'USD'])
            ->assertSessionHasNoErrors();
        $this->get($base)->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->where('default_currency', 'USD'));
    }

    public function test_currency_is_fixed_even_when_the_first_account_is_the_only_one(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Currency']);
        $base = "/teams/{$team->code}/accounts";
        $data = ['name' => 'First', 'opening_balance' => '0', 'currency' => 'VND'];
        $this->actingAs($owner)->post($base, $data)->assertSessionHasNoErrors();
        $account = Account::query()->where('finance_scope_id', $team->id)->firstOrFail();

        $this->putJson("$base/{$account->id}", [...$data, 'currency' => 'USD'])
            ->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->assertSame('VND', $account->fresh()->currency);
        $this->assertSame('VND', $team->fresh()->currency_code);
    }

    public function test_archived_accounts_still_determine_currency(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Archived currency']);
        $archived = new Account(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Archived', 'opening_balance' => '0', 'currency' => 'VND']);
        $archived->forceFill(['deleted_at' => now()])->save();
        $team->update(['currency_code' => null]); // Legacy account determines the code.

        $this->actingAs($owner)->postJson("/teams/{$team->code}/accounts", [
            'name' => 'Wrong', 'opening_balance' => '0', 'currency' => 'USD',
        ])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->postJson("/teams/{$team->code}/accounts", [
            'name' => 'Same', 'opening_balance' => '0', 'currency' => 'VND',
        ])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $backfill = app(\App\Services\Scopes\ScopeCurrencyBackfill::class);
        $backfill->apply($team, $owner, 'archived-team', $backfill->inspect($team));
        $this->post("/teams/{$team->code}/accounts", [
            'name' => 'Same', 'opening_balance' => '0', 'currency' => 'VND',
        ])->assertSessionHasNoErrors();
        $this->assertSame('VND', $team->fresh()->currency_code);
        $this->assertDatabaseMissing('accounts', ['finance_scope_id' => $team->id, 'name' => 'Wrong']);
    }

    public function test_usd_team_accepts_cents_and_rejects_other_currencies(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'USD', 'currency' => 'USD']);
        $base = "/teams/{$team->code}/accounts";
        $this->actingAs($owner)->post($base, ['name' => 'USD 1', 'opening_balance' => '0.01', 'currency' => 'USD'])
            ->assertSessionHasNoErrors();
        $this->post($base, ['name' => 'USD 2', 'opening_balance' => '1.25', 'currency' => 'USD'])
            ->assertSessionHasNoErrors();
        $this->postJson($base, ['name' => 'VND', 'opening_balance' => '0', 'currency' => 'VND'])
            ->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->postJson($base, ['name' => 'Bad cents', 'opening_balance' => '0.001', 'currency' => 'USD'])
            ->assertUnprocessable()->assertJsonValidationErrors('opening_balance');
        $this->assertSame('USD', $team->fresh()->currency_code);
        $this->assertArrayNotHasKey('currency', $team->fresh()->metadata ?? []);
        $this->assertSame(2, Account::query()->where('finance_scope_id', $team->id)->count());
    }

    public function test_mixed_existing_accounts_block_any_new_account(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Mixed']);
        $team->update(['currency_code' => null]); // Legacy mixed ledger.
        foreach (['VND', 'USD'] as $currency) {
            \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
                'name' => $currency, 'opening_balance' => '0', 'currency' => $currency]);
        }
        $this->actingAs($owner)->postJson("/teams/{$team->code}/accounts", [
            'name' => 'Another', 'opening_balance' => '0', 'currency' => 'VND',
        ])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->assertSame(2, Account::query()->where('finance_scope_id', $team->id)->count());
        $this->assertArrayNotHasKey('currency', $team->fresh()->metadata ?? []);
    }

    public function test_failed_first_account_does_not_fix_currency(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Failed first account']);
        $team->update(['currency_code' => null]); // Legacy Team without a canonical code.
        $base = "/teams/{$team->code}/accounts";
        $this->actingAs($owner)->postJson($base, [
            'name' => 'Invalid USD', 'opening_balance' => '0.001', 'currency' => 'USD',
        ])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->assertArrayNotHasKey('currency', $team->fresh()->metadata ?? []);
        $backfill = app(\App\Services\Scopes\ScopeCurrencyBackfill::class);
        $backfill->apply($team, $owner, 'empty-team', $backfill->inspect($team));
        $this->post($base, ['name' => 'Valid VND', 'opening_balance' => '0', 'currency' => 'VND'])
            ->assertSessionHasNoErrors();
        $this->assertSame('VND', $team->fresh()->currency_code);
        $this->assertDatabaseMissing('accounts', ['finance_scope_id' => $team->id, 'name' => 'Invalid USD']);
    }

    public function test_unknown_historical_transaction_currency_blocks_new_accounts(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Unknown history']);
        $account = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Historical', 'opening_balance' => '0', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'History', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id,
            'name' => 'History', 'depth' => 1, 'path' => '/history/']);
        DB::table('transactions')->insert(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Unknown', 'amount' => '1', 'transaction_date' => '2026-11-01',
            'currency_snapshot' => null, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($owner)->postJson("/teams/{$team->code}/accounts", [
            'name' => 'Another', 'opening_balance' => '0', 'currency' => 'VND',
        ])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->assertDatabaseMissing('accounts', ['finance_scope_id' => $team->id, 'name' => 'Another']);
        $this->assertArrayNotHasKey('currency', $team->fresh()->metadata ?? []);
    }

    public function test_mixed_team_cannot_create_an_expense(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Mixed expense']);
        $team->update(['currency_code' => null]); // Legacy mixed ledger.
        foreach (['VND', 'USD'] as $currency) {
            $account = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
                'name' => $currency, 'opening_balance' => '0', 'currency' => $currency, 'is_active' => true]);
            if ($currency === 'VND') {
                $vnd = $account;
            }
        }
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id,
            'name' => 'Expense', 'depth' => 1, 'path' => '/expense/', 'is_active' => true]);
        $role = Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-owner')->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $this->actingAs($owner)->postJson("/teams/{$team->code}/transactions", [
            'account_id' => $vnd->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Must not be created', 'amount' => '100', 'transaction_date' => '2026-11-20',
            'splits_enabled' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertDatabaseMissing('transactions', ['finance_scope_id' => $team->id, 'name' => 'Must not be created']);
    }
}
