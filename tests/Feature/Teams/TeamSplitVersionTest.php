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
