<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransactionDateAnchorTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_date_fields_are_anchored_with_the_project_scope(): void
    {
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $user->id,
            'name' => 'Anchored project', 'code' => 'ANCHOR-PROJECT', 'starts_at' => '2026-12-17']);
        $anchor = DB::table('scope_time_anchors')->where('entity_type', 'project')->where('entity_id', $project->id)
            ->where('field_key', 'starts_at')->first();
        $this->assertNotNull($anchor);
        $this->assertSame($project->finance_scope_id, $anchor->scope_id);
        $this->assertSame('2026-12-16 17:00:00.000000', $anchor->instant_utc);
        $this->assertDatabaseMissing('scope_time_anchors', ['entity_type' => 'project', 'entity_id' => $project->id, 'field_key' => 'ends_at']);
        $project->update(['starts_at' => '2026-12-18', 'ends_at' => '2026-12-20']);
        $this->assertSame('2026-12-17 17:00:00.000000', DB::table('scope_time_anchors')->where('id', $anchor->id)->value('instant_utc'));
        $this->assertDatabaseHas('scope_time_anchor_history', ['entity_type' => 'project', 'entity_id' => $project->id, 'field_key' => 'starts_at']);
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'project', 'entity_id' => $project->id, 'field_key' => 'ends_at']);
    }

    public function test_budget_goal_and_goal_history_date_fields_are_anchored(): void
    {
        [$user, $scope, $account, $leaf] = $this->fixture('Asia/Ho_Chi_Minh');
        $budget = \App\Models\Budget::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-12-17', 'amount' => '100']);
        $goal = \App\Models\Goal::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'name' => 'Anchored goal', 'target_amount' => '100', 'target_date' => '2026-12-17']);
        $history = \App\Models\GoalProgressHistory::create(['goal_id' => $goal->id, 'actor_user_id' => $user->id,
            'amount' => '1', 'recorded_on' => '2026-12-17', 'idempotency_key' => 'date-anchor-test']);
        foreach ([['budget', $budget->id, 'period_start'], ['goal', $goal->id, 'target_date'],
            ['goal_progress_history', $history->id, 'recorded_on']] as [$type, $id, $field]) {
            $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => $type, 'entity_id' => $id,
                'scope_id' => $scope->id, 'field_key' => $field, 'instant_utc' => '2026-12-16 17:00:00.000000']);
        }
        $budget->update(['period_start' => '2026-12-18']);
        $goal->update(['target_date' => null]);
        $history->update(['recorded_on' => '2026-12-19']);
        foreach ([['budget', $budget->id, 'period_start'], ['goal', $goal->id, 'target_date'],
            ['goal_progress_history', $history->id, 'recorded_on']] as [$type, $id, $field]) {
            $this->assertDatabaseHas('scope_time_anchor_history', ['entity_type' => $type, 'entity_id' => $id, 'field_key' => $field]);
        }
        $this->assertDatabaseMissing('scope_time_anchors', ['entity_type' => 'goal', 'entity_id' => $goal->id, 'field_key' => 'target_date']);
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'goal_progress_history', 'entity_id' => $history->id,
            'field_key' => 'recorded_on', 'instant_utc' => '2026-12-18 17:00:00.000000']);
    }

    public function test_team_batch_and_organization_mapping_boundaries_are_anchored(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        [$user, , , $leaf] = $this->fixture('Asia/Ho_Chi_Minh');
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $team = app(\App\Services\Teams\TeamScopeService::class)->createTeam($user, ['name' => 'Anchor team']);
        $batch = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $team->id,
            'period_start' => '2026-12-17', 'period_end' => '2026-12-18', 'currency' => 'VND', 'status' => 'draft']);
        $category = Category::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $organization->id, 'name' => 'Target', 'type' => 'expense']);
        $target = SubCategory::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $organization->id, 'category_id' => $category->id, 'name' => 'Target leaf']);
        $mapping = \App\Models\FinanceCategoryMapping::create(['source_sub_category_id' => $leaf->id,
            'target_scope_id' => $organization->id, 'target_sub_category_id' => $target->id, 'mapping_type' => 'default',
            'allocation_percent' => 100, 'priority' => 0, 'effective_from' => '2026-12-17']);
        foreach ([['team_settlement_batch', $batch->id, $team->id, 'period_start'],
            ['finance_category_mapping', $mapping->id, $organization->id, 'effective_from']] as [$type, $id, $scopeId, $field]) {
            $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => $type, 'entity_id' => $id,
                'scope_id' => $scopeId, 'field_key' => $field, 'instant_utc' => '2026-12-16 17:00:00.000000']);
        }
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'team_settlement_batch', 'entity_id' => $batch->id, 'field_key' => 'period_end']);
        $this->assertDatabaseMissing('scope_time_anchors', ['entity_type' => 'finance_category_mapping', 'entity_id' => $mapping->id, 'field_key' => 'effective_to']);
        $batch->update(['period_end' => '2026-12-19']);
        $mapping->update(['effective_from' => '2026-12-18', 'effective_to' => '2026-12-20']);
        $this->assertDatabaseHas('scope_time_anchor_history', ['entity_type' => 'team_settlement_batch', 'entity_id' => $batch->id, 'field_key' => 'period_end']);
        $this->assertDatabaseHas('scope_time_anchor_history', ['entity_type' => 'finance_category_mapping', 'entity_id' => $mapping->id, 'field_key' => 'effective_from']);
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'finance_category_mapping', 'entity_id' => $mapping->id, 'field_key' => 'effective_to']);
        $mapping->delete();
        $this->assertDatabaseMissing('scope_time_anchors', ['entity_type' => 'finance_category_mapping', 'entity_id' => $mapping->id]);
        $this->assertDatabaseHas('scope_time_anchor_history', ['entity_type' => 'finance_category_mapping',
            'entity_id' => $mapping->id, 'field_key' => 'effective_from', 'change_kind' => 'deleted']);
    }

    public function test_date_only_transaction_records_original_midnight_and_updates_atomically(): void
    {
        [$user, $scope, $account, $leaf] = $this->fixture('Asia/Ho_Chi_Minh');
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Anchor', 'amount' => '100', 'transaction_date' => '2026-12-17']);
        $anchor = DB::table('scope_time_anchors')->where('entity_type', 'transaction')
            ->where('entity_id', $transaction->id)->where('field_key', 'transaction_date')->first();
        $this->assertSame('2026-12-16 17:00:00.000000', $anchor->instant_utc);
        $this->assertSame('2026-12-17', $anchor->original_local_date);
        $this->assertSame('Asia/Ho_Chi_Minh', $anchor->origin_zone);
        $this->assertSame('local_midnight', $anchor->source_kind);
        $this->assertSame(25200, $anchor->origin_offset_seconds);
        $this->assertDatabaseMissing('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $transaction->id, 'field_key' => 'due_date']);

        $transaction->update(['name' => 'Renamed']);
        $this->assertSame($anchor->instant_utc, DB::table('scope_time_anchors')->where('id', $anchor->id)->value('instant_utc'));
        $transaction->update(['transaction_date' => '2026-12-18', 'due_date' => '2026-12-20']);
        $this->assertSame('2026-12-17 17:00:00.000000', DB::table('scope_time_anchors')->where('id', $anchor->id)->value('instant_utc'));
        $this->assertDatabaseHas('scope_time_anchor_history', ['entity_type' => 'transaction', 'entity_id' => $transaction->id, 'field_key' => 'transaction_date']);
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $transaction->id, 'field_key' => 'due_date']);
        $transaction->update(['due_date' => null]);
        $this->assertDatabaseMissing('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $transaction->id, 'field_key' => 'due_date']);
        $this->assertDatabaseHas('scope_time_anchor_history', ['entity_type' => 'transaction', 'entity_id' => $transaction->id, 'field_key' => 'due_date', 'change_kind' => 'cleared']);
        $transaction->update(['due_date' => '2026-12-21']);
        $this->assertSame(2, (int) DB::table('scope_time_anchors')->where('entity_type', 'transaction')
            ->where('entity_id', $transaction->id)->where('field_key', 'due_date')->value('source_revision'));
    }

    public function test_anchor_storage_failure_rolls_back_the_transaction_and_account_lock(): void
    {
        [$user, $scope, $account, $leaf] = $this->fixture('Asia/Ho_Chi_Minh');
        DB::statement("CREATE TRIGGER fail_anchor BEFORE INSERT ON scope_time_anchors BEGIN SELECT RAISE(ABORT, 'anchor failure'); END");
        try {
            Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
                'status' => 'settled', 'name' => 'Failed anchor storage', 'amount' => '100', 'transaction_date' => '2026-12-17']);
            $this->fail('Storage failure must abort the transaction.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('anchor failure', $exception->getMessage());
            $this->assertDatabaseMissing('transactions', ['name' => 'Failed anchor storage']);
            $this->assertNull($account->fresh()->currency_locked_at);
        }
    }

    public function test_skipped_entire_date_rejects_the_transaction_write(): void
    {
        [$user, $scope, $account, $leaf] = $this->fixture('Pacific/Apia');
        try {
            Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
                'status' => 'settled', 'name' => 'Invalid midnight', 'amount' => '100', 'transaction_date' => '2011-12-30']);
            $this->fail('A nonexistent local date must not be saved.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('transaction_date', $exception->errors());
            $this->assertDatabaseMissing('transactions', ['name' => 'Invalid midnight']);
            $this->assertNull($account->fresh()->currency_locked_at);
        }
    }

    public function test_explicit_midnight_resolution_is_persisted_and_rejects_invalid_choices(): void
    {
        [$user, $scope, $account, $leaf] = $this->fixture('America/Sao_Paulo');
        $attributes = ['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Resolved midnight', 'amount' => '100', 'transaction_date' => '2018-11-04'];
        $transaction = new Transaction($attributes);
        $transaction->chooseDateResolutions(['transaction_date' => ['time' => '01:00:00', 'offset_seconds' => -7200]]);
        $transaction->save();
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $transaction->id,
            'field_key' => 'transaction_date', 'instant_utc' => '2018-11-04 03:00:00.000000',
            'origin_zone' => 'America/Sao_Paulo', 'source_kind' => 'explicit_local', 'origin_offset_seconds' => -7200]);

        $invalid = new Transaction([...$attributes, 'name' => 'Invalid resolution']);
        $invalid->chooseDateResolutions(['transaction_date' => ['time' => '01:00:00', 'offset_seconds' => -10800]]);
        try {
            $invalid->save();
            $this->fail('An invalid offset must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('transaction_date', $exception->errors());
            $this->assertDatabaseMissing('transactions', ['name' => 'Invalid resolution']);
        }
    }

    public function test_explicit_resolution_requires_a_changed_recognized_non_null_date(): void
    {
        [$user, $scope, $account, $leaf] = $this->fixture('America/Havana');
        $attributes = ['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Bad field resolution', 'amount' => '100', 'transaction_date' => '2020-10-31'];
        foreach (['unknown_date' => ['time' => '00:00:00', 'offset_seconds' => -18000],
            'due_date' => ['time' => '00:00:00', 'offset_seconds' => -18000],
            'transaction_date' => null] as $field => $choice) {
            $transaction = new Transaction($attributes);
            $transaction->chooseDateResolutions([$field => $choice]);
            try {
                $transaction->save();
                $this->fail('A choice for an unknown or empty field must not be ignored.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertDatabaseMissing('transactions', ['name' => 'Bad field resolution']);
            }
        }
    }

    public function test_explicit_resolution_works_for_other_anchored_models_and_does_not_persist_as_input(): void
    {
        [$user, $scope, $account] = $this->fixture('America/Havana');
        $goal = new \App\Models\Goal(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'name' => 'Repeated midnight', 'target_amount' => '100', 'target_date' => '2020-11-01']);
        $goal->chooseDateResolutions(['target_date' => ['time' => '00:00:00', 'offset_seconds' => -18000]])->save();
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'goal', 'entity_id' => $goal->id,
            'field_key' => 'target_date', 'instant_utc' => '2020-11-01 05:00:00.000000',
            'origin_zone' => 'America/Havana', 'source_kind' => 'explicit_local', 'origin_offset_seconds' => -18000]);
        $goal->update(['name' => 'Renamed goal']);
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'goal', 'entity_id' => $goal->id,
            'field_key' => 'target_date', 'instant_utc' => '2020-11-01 05:00:00.000000', 'source_revision' => 1]);
    }

    public function test_legacy_date_edit_requires_source_provenance_and_keeps_the_previous_anchor_in_history(): void
    {
        [$user, $scope, $account, $leaf] = $this->fixture('Asia/Ho_Chi_Minh');
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Legacy source', 'amount' => '100', 'transaction_date' => '2026-12-17']);
        DB::table('scope_time_anchors')->where('entity_type', 'transaction')->where('entity_id', $transaction->id)->delete();
        try {
            $transaction->update(['transaction_date' => '2026-12-18']);
            $this->fail('Legacy date without provenance must not be overwritten.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('transaction_date', $exception->errors());
            $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        }
        $scope->update(['metadata' => ['timezone_provenance' => ['zone' => 'Asia/Ho_Chi_Minh',
            'source' => 'confirmed source', 'confirmed_by_user_id' => $user->id, 'confirmed_at' => '2026-12-22T00:00:00Z']]]);
        $transaction = $transaction->fresh();
        $transaction->update(['transaction_date' => '2026-12-18']);
        $history = DB::table('scope_time_anchor_history')->where('entity_type', 'transaction')->where('entity_id', $transaction->id)->first();
        $before = json_decode($history->before_state, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('2026-12-16 17:00:00.000000', $before['instant_utc']);
        $this->assertSame('Asia/Ho_Chi_Minh', $before['origin_zone']);
        $this->assertSame('2026-12-18', $transaction->fresh()->transaction_date->toDateString());
    }

    public function test_transaction_scope_cannot_change_without_a_scope_transfer_workflow(): void
    {
        [$user, $scope, $account, $leaf] = $this->fixture('Asia/Ho_Chi_Minh');
        $other = app(PersonalFinanceScopeService::class)->getOrCreateForUser(User::factory()->create());
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Scoped anchor', 'amount' => '100', 'transaction_date' => '2026-12-17']);
        try {
            $transaction->update(['finance_scope_id' => $other->id]);
            $this->fail('A transaction and its anchor must not silently move to another scope.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('finance_scope_id', $exception->errors());
            $this->assertSame($scope->id, $transaction->fresh()->finance_scope_id);
            $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $scope->id, 'entity_id' => $transaction->id, 'entity_type' => 'transaction']);
        }
    }

    private function fixture(string $zone): array
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['business_timezone' => $zone]);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Anchor account', 'currency' => 'VND', 'opening_balance' => 0]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Anchor category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Anchor leaf']);
        return [$user, $scope, $account, $leaf];
    }
}
