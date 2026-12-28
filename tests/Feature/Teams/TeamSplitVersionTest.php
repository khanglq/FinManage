<?php

namespace Tests\Feature\Teams;

use App\Models\Account;
use App\Models\Category;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamTransactionSplitService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamSplitVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_transaction_automatically_anchors_repeated_midnight(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $team->forceFill(['business_timezone' => 'America/Havana'])->save();
        $this->actingAs($owner)->postJson("/teams/{$team->code}/transactions", [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Automatic team fold', 'amount' => '100', 'transaction_date' => '2020-11-01',
            'splits_enabled' => false, 'scope_settings_version' => $team->settings_version,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $transaction = Transaction::where('finance_scope_id', $team->id)->where('name', 'Automatic team fold')->firstOrFail();
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $team->id, 'entity_type' => 'transaction',
            'entity_id' => $transaction->id, 'field_key' => 'transaction_date', 'source_kind' => 'auto_local',
            'origin_offset_seconds' => -14400, 'instant_utc' => '2020-11-01 04:00:00.000000']);
    }

    public function test_planned_team_expense_uses_due_date_only(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'type' => 'upcoming_expense', 'name' => 'Planned team expense', 'amount' => '100',
            'due_date' => '2026-11-20', 'scope_settings_version' => $team->settings_version];
        $this->actingAs($owner)->postJson("/teams/{$team->code}/transactions", $payload)
            ->assertRedirect()->assertSessionHasNoErrors();
        $transaction = Transaction::where('finance_scope_id', $team->id)->where('name', 'Planned team expense')->firstOrFail();
        $this->assertNull($transaction->transaction_date);
        $this->assertSame('2026-11-20', $transaction->due_date->toDateString());
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $team->id, 'entity_type' => 'transaction',
            'entity_id' => $transaction->id, 'field_key' => 'due_date']);
        $payment = [
            'account_id' => $account->id, 'payment_date' => '2026-11-21', 'scope_settings_version' => $team->settings_version,
        ];
        $url = "/teams/{$team->code}/transactions/{$transaction->id}/pay";
        $member = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member);
        $this->actingAs($member)->postJson($url, $payment)->assertForbidden();
        $this->actingAs($owner)->postJson($url, $payment)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('expense', $transaction->fresh()->type);
        $this->assertSame('2026-11-21', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-11-20', $transaction->fresh()->due_date->toDateString());
        $this->postJson($url, $payment)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($url, [...$payment, 'payment_date' => '2026-11-19'])->assertUnprocessable()->assertJsonValidationErrors('transaction');
    }

    public function test_stale_split_version_cannot_overwrite_an_expense(): void
    {
        [$owner, $team, $account, $leaf, $transaction] = $this->fixture();
        $this->actingAs($owner)->putJson("/teams/{$team->code}/transactions/{$transaction->id}", [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Stale overwrite', 'amount' => '200', 'transaction_date' => '2026-11-20',
            'splits_enabled' => false, 'split_version' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('split_version');

        $this->assertSame('Original', $transaction->fresh()->name);
        $this->assertSame('100.000', $transaction->fresh()->amount);
        $this->assertSame(1, DB::table('team_transaction_split_revisions')->where('transaction_id', $transaction->id)->count());
    }

    public function test_current_version_is_required_and_allows_the_update(): void
    {
        [$owner, $team, $account, $leaf, $transaction] = $this->fixture();
        $url = "/teams/{$team->code}/transactions/{$transaction->id}";
        $this->actingAs($owner)->get("/teams/{$team->code}/transactions")
            ->assertInertia(fn (Assert $page) => $page->where('items.data.0.team_split_revisions.0.version', 1));
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Current edit', 'amount' => '200', 'transaction_date' => '2026-11-20', 'splits_enabled' => false];
        $this->actingAs($owner)->putJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('split_version');
        $this->assertSame('Original', $transaction->fresh()->name);
        $this->putJson($url, [...$payload, 'split_version' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Current edit', $transaction->fresh()->name);
        $this->assertSame('200.000', $transaction->fresh()->amount);
    }

    public function test_team_date_resolution_uses_current_scope_and_rejects_stale_settings(): void
    {
        [$owner, $team] = $this->fixture();
        $team->forceFill(['business_timezone' => 'America/Havana'])->save();
        $url = "/teams/{$team->code}/date-resolution";
        $params = ['date' => '2020-11-01', 'time' => '00:00:00', 'scope_settings_version' => $team->settings_version];
        $this->actingAs($owner)->getJson($url.'?'.http_build_query($params))->assertOk()
            ->assertJsonPath('timezone', 'America/Havana')->assertJsonCount(2, 'candidates');
        $this->getJson($url.'?'.http_build_query([...$params, 'time' => '01:00:00']))
            ->assertUnprocessable()->assertJsonValidationErrors('time');
        $this->getJson($url.'?'.http_build_query([...$params, 'scope_settings_version' => $team->settings_version + 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $team->forceFill(['business_timezone' => 'Pacific/Apia'])->save();
        $this->getJson($url.'?'.http_build_query([...$params, 'date' => '2011-12-30']))
            ->assertOk()->assertJsonPath('date_exists', false)->assertJsonCount(0, 'candidates');
        $outsider = User::factory()->create(['status' => 'active']);
        $this->actingAs($outsider)->getJson($url.'?'.http_build_query($params))->assertNotFound();
    }

    public function test_team_transaction_accepts_an_explicit_valid_local_time_when_midnight_is_skipped(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $team->forceFill(['business_timezone' => 'America/Sao_Paulo'])->save();
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Team DST gap', 'amount' => '100', 'transaction_date' => '2018-11-04',
            'splits_enabled' => false, 'scope_settings_version' => $team->settings_version,
            'date_resolutions' => ['transaction_date' => ['time' => '01:00:00', 'offset_seconds' => -7200]]];

        $invalid = $payload;
        $invalid['date_resolutions']['transaction_date']['offset_seconds'] = -10800;
        $this->actingAs($owner)->postJson("/teams/{$team->code}/transactions", $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors('transaction_date');
        $this->assertDatabaseMissing('transactions', ['finance_scope_id' => $team->id, 'name' => 'Team DST gap']);
        $this->actingAs($owner)->postJson("/teams/{$team->code}/transactions", $payload)
            ->assertRedirect()->assertSessionHasNoErrors();
        $transaction = Transaction::query()->where('finance_scope_id', $team->id)->where('name', 'Team DST gap')->firstOrFail();
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $team->id, 'entity_type' => 'transaction',
            'entity_id' => $transaction->id, 'field_key' => 'transaction_date', 'source_kind' => 'explicit_local',
            'origin_offset_seconds' => -7200, 'instant_utc' => '2018-11-04 03:00:00.000000']);
    }

    public function test_team_transaction_update_accepts_a_selected_repeated_midnight(): void
    {
        [$owner, $team, $account, $leaf, $transaction] = $this->fixture();
        $team->forceFill(['business_timezone' => 'America/Havana'])->save();
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Team DST fold', 'amount' => '100', 'transaction_date' => '2020-11-01',
            'splits_enabled' => false, 'split_version' => 1, 'scope_settings_version' => $team->settings_version,
            'date_resolutions' => ['transaction_date' => ['time' => '00:00:00', 'offset_seconds' => -18000]]];
        $this->actingAs($owner)->putJson("/teams/{$team->code}/transactions/{$transaction->id}", $payload)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $team->id, 'entity_type' => 'transaction',
            'entity_id' => $transaction->id, 'field_key' => 'transaction_date', 'source_kind' => 'explicit_local',
            'origin_offset_seconds' => -18000, 'instant_utc' => '2020-11-01 05:00:00.000000']);
    }

    public function test_new_expense_accepts_an_empty_version_and_has_no_split(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $this->actingAs($owner)->postJson("/teams/{$team->code}/transactions", [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'New expense', 'amount' => '100', 'transaction_date' => '2026-11-20',
            'splits_enabled' => false, 'split_version' => null,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $expense = Transaction::query()->where('finance_scope_id', $team->id)->where('name', 'New expense')->firstOrFail();
        $this->assertSame(0, $expense->teamSplits()->count());
        $this->assertSame(0, $expense->teamSplitRevisions()->count());
    }

    public function test_new_split_keeps_participant_order_and_revision_snapshot(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $first = User::factory()->create(['status' => 'active']);
        $second = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $first);
        app(TeamScopeService::class)->addAcceptedMember($team, $second);
        $participants = [$second->id, $first->id, $owner->id];
        $this->actingAs($owner)->postJson("/teams/{$team->code}/transactions", [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Ordered expense', 'amount' => '100001', 'transaction_date' => '2026-11-20',
            'splits_enabled' => true, 'split_mode' => 'equal', 'participant_ids' => $participants,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $expense = Transaction::query()->where('finance_scope_id', $team->id)->where('name', 'Ordered expense')->firstOrFail();
        $splits = $expense->fresh()->teamSplits;
        $this->assertSame($participants, $splits->pluck('member_user_id')->all());
        $this->assertSame(['33334.000', '33333.000', '33334.000'], $splits->pluck('amount')->all());
        $revision = DB::table('team_transaction_split_revisions')->where('transaction_id', $expense->id)->first();
        $this->assertSame(1, $revision->version);
        $this->assertSame($owner->id, $revision->actor_user_id);
        $this->assertSame([], json_decode($revision->before_state, true, flags: JSON_THROW_ON_ERROR));
        $after = json_decode($revision->after_state, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($participants, array_column($after, 'member_user_id'));
        $this->assertSame(['33334.000', '33333.000', '33334.000'], array_column($after, 'amount'));
    }

    public function test_invalid_participants_and_custom_total_leave_expense_and_revision_unchanged(): void
    {
        [$owner, $team, , , $transaction] = $this->fixture();
        $metadata = $team->metadata ?? [];
        $metadata['currency'] = 'VND';
        $team->update(['metadata' => $metadata]);
        $outsider = User::factory()->create(['status' => 'active']);
        foreach ([
            ['enabled' => true, 'mode' => 'equal', 'participant_ids' => [$outsider->id]],
            ['enabled' => true, 'mode' => 'equal', 'participant_ids' => [$owner->id, $owner->id]],
            ['enabled' => true, 'mode' => 'custom', 'participant_ids' => [$owner->id], 'amounts' => [$owner->id => '99']],
        ] as $input) {
            try {
                app(TeamTransactionSplitService::class)->replaceSplits($transaction, $input, $owner);
                $this->fail('Invalid split must be rejected.');
            } catch (ValidationException) {
                $this->assertSame('100.000', $transaction->fresh()->amount);
                $this->assertSame(0, $transaction->teamSplits()->count());
                $this->assertSame([1], $transaction->teamSplitRevisions()->pluck('version')->all());
            }
        }
    }

    public function test_equal_and_exact_splits_preserve_members_and_amounts_after_reload(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $first = User::factory()->create(['status' => 'active']);
        $second = User::factory()->create(['status' => 'active']);
        $third = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $first);
        app(TeamScopeService::class)->addAcceptedMember($team, $second);
        app(TeamScopeService::class)->addAcceptedMember($team, $third);
        $base = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'amount' => '100000', 'transaction_date' => '2026-11-20', 'splits_enabled' => true];
        $this->actingAs($owner)->postJson("/teams/{$team->code}/transactions", [...$base, 'name' => 'Equal reload',
            'split_mode' => 'equal', 'participant_ids' => [$owner->id, $first->id, $second->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $equal = Transaction::query()->where('finance_scope_id', $team->id)->where('name', 'Equal reload')->firstOrFail()->teamSplits;
        $this->assertSame([$owner->id, $first->id, $second->id], $equal->pluck('member_user_id')->all());
        $this->assertSame(['33334.000', '33333.000', '33333.000'], $equal->pluck('amount')->all());

        $this->postJson("/teams/{$team->code}/transactions", [...$base, 'name' => 'Exact reload', 'split_mode' => 'custom',
            'participant_ids' => [$first->id, $second->id], 'split_amounts' => [$first->id => '70000', $second->id => '30000']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $exact = Transaction::query()->where('finance_scope_id', $team->id)->where('name', 'Exact reload')->firstOrFail()->teamSplits;
        $this->assertSame([$first->id, $second->id], $exact->pluck('member_user_id')->all());
        $this->assertSame(['70000.000', '30000.000'], $exact->pluck('amount')->all());

        $this->postJson("/teams/{$team->code}/transactions", [...$base, 'name' => 'Creator outside', 'amount' => '100001',
            'split_mode' => 'equal', 'participant_ids' => [$first->id, $second->id, $third->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $outside = Transaction::query()->where('finance_scope_id', $team->id)->where('name', 'Creator outside')->firstOrFail()->teamSplits;
        $this->assertSame([$first->id, $second->id, $third->id], $outside->pluck('member_user_id')->all());
        $this->assertSame(['33334.000', '33334.000', '33333.000'], $outside->pluck('amount')->all());
    }

    private function fixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Split version']);
        $account = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'VND', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id,
            'name' => 'Expense leaf', 'depth' => 1, 'path' => '/test/', 'is_active' => true]);
        $role = Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-owner')->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $transaction = Transaction::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Original', 'amount' => '100', 'transaction_date' => '2026-11-20']);
        DB::table('team_transaction_split_revisions')->insert(['transaction_id' => $transaction->id,
            'finance_scope_id' => $team->id, 'actor_user_id' => $owner->id, 'version' => 1, 'action' => 'disable',
            'before_state' => '[]', 'after_state' => '[]', 'created_at' => now()]);

        return [$owner, $team, $account, $leaf, $transaction];
    }
}
