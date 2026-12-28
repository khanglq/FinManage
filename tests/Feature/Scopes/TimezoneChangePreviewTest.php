<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Category;
use App\Models\Goal;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\TimezoneChangePreview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TimezoneChangePreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_reports_an_unpublished_budget_period_slot(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $budget = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'sub_category_id' => $transaction->sub_category_id, 'period_start' => '2026-12-01', 'amount' => '100']);
        DB::table('budgets')->where('id', $budget->id)->update(['period_slot' => $budget->id]);

        $preview = app(TimezoneChangePreview::class)->handle($scope, $user, 'America/Los_Angeles');

        $this->assertContains(['code' => 'period_slot_not_published', 'entity_type' => 'budget', 'entity_id' => $budget->id], $preview['exceptions']);
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame((int) $budget->id, (int) DB::table('budgets')->where('id', $budget->id)->value('period_slot'));
    }

    public function test_stored_preview_is_bound_to_actor_scope_versions_and_expires(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($scope, $user, 'America/Los_Angeles');
        $this->assertArrayHasKey('preview_id', $preview);
        $this->assertArrayNotHasKey('dependency_versions', $preview);
        $stored = DB::table('migration_runs')->where('run_key', $preview['preview_id'])->first();
        $this->assertNotNull($stored);
        $this->assertSame((int) $user->id, (int) $stored->started_by_user_id);
        $this->assertSame((int) $scope->id, (int) $stored->scope_id);
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame($preview['preview_id'], $registry->read($preview['preview_id'], $user)['preview_id']);

        try {
            $registry->read($preview['preview_id'], User::factory()->create());
            $this->fail('A preview must not be readable by another actor.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        }
        $transaction->update(['name' => 'Changed after preview']);
        try {
            $registry->read($preview['preview_id'], $user);
            $this->fail('A preview must become stale when a dependency changes.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $next = $registry->create($scope->fresh(), $user, 'America/Los_Angeles');
        $this->travelTo(now()->addMinutes(16));
        try {
            $registry->read($next['preview_id'], $user);
            $this->fail('An expired preview must not be accepted.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('preview', $exception->errors());
        } finally {
            $this->travelBack();
        }
    }

    public function test_stored_preview_ignores_unrelated_scope_but_rejects_a_new_linked_obligation(): void
    {
        [$user, $scope] = $this->fixture();
        $owner = User::factory()->create();
        $team = \App\Models\FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id,
            'name' => 'New dependency team', 'code' => 'NEW-DEPENDENCY-TEAM', 'status' => 'active',
            'business_timezone' => 'Asia/Ho_Chi_Minh']);
        $batch = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $team->id,
            'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'status' => 'closed']);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($scope, $user, 'America/Los_Angeles');
        $other = app(PersonalFinanceScopeService::class)->getOrCreateForUser(User::factory()->create());
        Account::create(['finance_scope_id' => $other->id, 'created_by_user_id' => $other->owner_user_id,
            'name' => 'Independent account', 'currency' => 'VND']);
        $this->assertSame($preview['preview_id'], $registry->read($preview['preview_id'], $user)['preview_id']);

        \App\Models\TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $user->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\ConflictHttpException::class);
        $registry->read($preview['preview_id'], $user);
    }

    public function test_stored_preview_rechecks_actor_access_before_reporting_stale_data(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($scope, $user, 'America/Los_Angeles');
        $user->update(['status' => 'inactive']);
        $transaction->update(['name' => 'Changed after access was removed']);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $registry->read($preview['preview_id'], $user);
    }

    public function test_stored_preview_does_not_report_expiry_after_actor_access_is_removed(): void
    {
        [$user, $scope] = $this->fixture();
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($scope, $user, 'America/Los_Angeles');
        $user->update(['status' => 'inactive']);
        $this->travelTo(now()->addMinutes(16));
        try {
            $registry->read($preview['preview_id'], $user);
            $this->fail('A removed actor must not receive preview status.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        } finally {
            $this->travelBack();
        }
    }

    public function test_preview_projects_date_only_from_original_instant_without_changing_the_scope(): void
    {
        [$user, $scope, $transaction, $goal] = $this->fixture();
        $beforeAnchors = DB::table('scope_time_anchors')->where('scope_id', $scope->id)->orderBy('id')->get()->toArray();
        $preview = app(TimezoneChangePreview::class)->handle($scope, $user, 'America/Los_Angeles');

        $this->assertSame('Asia/Ho_Chi_Minh', $preview['from']);
        $this->assertSame('America/Los_Angeles', $preview['to']);
        $this->assertSame((int) $scope->fresh()->data_revision, $preview['data_revision']);
        $this->assertSame((int) $scope->fresh()->settings_version, $preview['settings_version']);
        $this->assertSame(1, $preview['counts']['transactions']);
        $this->assertSame(1, $preview['counts']['accounts']);
        $this->assertContains(['entity_type' => 'transaction', 'entity_id' => $transaction->id, 'field' => 'transaction_date',
            'before' => '2026-12-17', 'after' => '2026-12-16', 'instant_utc' => '2026-12-16T17:00:00.000000Z'], $preview['changes']);
        $this->assertContains(['entity_type' => 'goal', 'entity_id' => $goal->id, 'field' => 'target_date',
            'before' => '2026-12-17', 'after' => '2026-12-16', 'instant_utc' => '2026-12-16T17:00:00.000000Z'], $preview['changes']);
        $this->assertSame([], $preview['exceptions']);
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        $this->assertEquals($beforeAnchors, DB::table('scope_time_anchors')->where('scope_id', $scope->id)->orderBy('id')->get()->toArray());
    }

    public function test_preview_refuses_a_scope_under_active_change(): void
    {
        [$user, $scope] = $this->fixture();
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'preview-fenced-scope-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\ConflictHttpException::class);
        app(TimezoneChangePreview::class)->handle($scope, $user, 'America/Los_Angeles');
    }

    public function test_preview_names_missing_anchor_and_refuses_unrelated_actor(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        DB::table('scope_time_anchors')->where('entity_type', 'transaction')->where('entity_id', $transaction->id)
            ->where('field_key', 'transaction_date')->delete();
        $preview = app(TimezoneChangePreview::class)->handle($scope, $user, 'America/Los_Angeles');
        $this->assertContains(['code' => 'missing_anchor', 'entity_type' => 'transaction', 'entity_id' => $transaction->id,
            'field' => 'transaction_date'], $preview['exceptions']);
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(TimezoneChangePreview::class)->handle($scope, User::factory()->create(), 'America/Los_Angeles');
    }

    public function test_preview_detects_inconsistent_or_orphaned_anchors(): void
    {
        [$user, $scope, $transaction, $goal] = $this->fixture();
        DB::table('scope_time_anchors')->where('entity_type', 'transaction')->where('entity_id', $transaction->id)
            ->where('field_key', 'transaction_date')->update(['instant_utc' => '2026-12-17 17:00:00.000000']);
        DB::table('goals')->where('id', $goal->id)->update(['target_date' => null]);
        $existing = (array) DB::table('scope_time_anchors')->where('entity_type', 'goal')->where('entity_id', $goal->id)->first();
        unset($existing['id']);
        $existing['entity_id'] = 999999;
        DB::table('scope_time_anchors')->insert($existing);

        $preview = app(TimezoneChangePreview::class)->handle($scope, $user, 'America/Los_Angeles');
        $this->assertContains(['code' => 'projection_mismatch', 'entity_type' => 'transaction', 'entity_id' => $transaction->id,
            'field' => 'transaction_date'], $preview['exceptions']);
        $this->assertContains(['code' => 'orphan_anchor', 'entity_type' => 'goal', 'entity_id' => $goal->id,
            'field' => 'target_date'], $preview['exceptions']);
        $this->assertContains(['code' => 'orphan_anchor', 'entity_type' => 'goal', 'entity_id' => 999999,
            'field' => 'target_date'], $preview['exceptions']);
    }

    public function test_preview_reports_malformed_anchor_instead_of_guessing_a_time(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        if (DB::getDriverName() === 'mysql') {
            try {
                DB::table('scope_time_anchors')->where('entity_type', 'transaction')->where('entity_id', $transaction->id)
                    ->where('field_key', 'transaction_date')->update(['instant_utc' => '2026-02-30 17:00:00.000000']);
                $this->fail('MySQL strict mode must reject the invalid datetime.');
            } catch (\Illuminate\Database\QueryException $exception) {
                $this->assertSame('22007', $exception->errorInfo[0]);
                $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
            }
            return;
        }
        DB::table('scope_time_anchors')->where('entity_type', 'transaction')->where('entity_id', $transaction->id)
            ->where('field_key', 'transaction_date')->update(['instant_utc' => '2026-02-30 17:00:00.000000']);
        $preview = app(TimezoneChangePreview::class)->handle($scope, $user, 'America/Los_Angeles');
        $this->assertContains(['code' => 'invalid_anchor', 'entity_type' => 'transaction', 'entity_id' => $transaction->id,
            'field' => 'transaction_date'], $preview['exceptions']);
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
    }

    public function test_preview_blocks_corrupt_anchor_provenance_even_when_the_projection_matches(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $anchor = DB::table('scope_time_anchors')->where('entity_type', 'transaction')
            ->where('entity_id', $transaction->id)->where('field_key', 'transaction_date');
        $original = (array) $anchor->first();
        unset($original['id']);
        foreach ([
            ['original_local_date' => '2026-12-18'],
            ['origin_offset_seconds' => 0],
            ['origin_zone' => 'not/a-zone'],
            ['source_kind' => 'unknown'],
            ['zone_rules_version' => ''],
        ] as $corruption) {
            $anchor->update([...$original, ...$corruption]);
            $preview = app(TimezoneChangePreview::class)->handle($scope, $user, 'America/Los_Angeles');
            $this->assertContains(['code' => 'invalid_anchor_provenance', 'entity_type' => 'transaction',
                'entity_id' => $transaction->id, 'field' => 'transaction_date'], $preview['exceptions']);
            $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        }
    }

    public function test_preview_accepts_exact_instants_with_consistent_source_provenance(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        DB::table('scope_time_anchors')->where('entity_type', 'transaction')->where('entity_id', $transaction->id)
            ->where('field_key', 'transaction_date')->update([
                'instant_utc' => '2026-12-16 17:30:00.123456', 'source_kind' => 'exact',
            ]);
        $preview = app(TimezoneChangePreview::class)->handle($scope, $user, 'America/Los_Angeles');

        $this->assertSame([], $preview['exceptions']);
        $this->assertContains(['entity_type' => 'transaction', 'entity_id' => $transaction->id, 'field' => 'transaction_date',
            'before' => '2026-12-17', 'after' => '2026-12-16', 'instant_utc' => '2026-12-16T17:30:00.123456Z'], $preview['changes']);
    }

    public function test_preview_reports_colliding_budget_months_before_any_write(): void
    {
        [$user, $scope, $transaction] = $this->fixture();
        $first = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'sub_category_id' => $transaction->sub_category_id, 'period_start' => '2026-11-30', 'amount' => '100']);
        $second = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'sub_category_id' => $transaction->sub_category_id, 'period_start' => '2026-12-01', 'amount' => '100']);
        $preview = app(TimezoneChangePreview::class)->handle($scope, $user, 'America/Los_Angeles');
        $this->assertContains(['code' => 'budget_month_collision', 'entity_type' => 'budget',
            'entity_ids' => [$first->id, $second->id], 'period_month' => '2026-11',
            'category_id' => $transaction->sub_category_id], $preview['exceptions']);
        $this->assertSame('2026-12-01', $second->fresh()->period_start->toDateString());
    }

    public function test_preview_detects_mapping_overlap_after_dst_changes_the_date_projection(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $organization = app(\App\Services\Scopes\OrganizationScopeService::class)->create($owner,
            ['name' => 'DST org', 'code' => 'DST-ORG', 'business_timezone' => 'America/Phoenix']);
        $projectScope = \App\Models\FinanceScope::create(['type' => 'project', 'parent_scope_id' => $organization->id,
            'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id, 'name' => 'DST project',
            'code' => 'DST-PROJECT', 'status' => 'active', 'business_timezone' => 'America/Phoenix']);
        $sourceCategory = Category::create(['finance_scope_id' => $projectScope->id, 'name' => 'Source', 'type' => 'expense']);
        $source = SubCategory::create(['finance_scope_id' => $projectScope->id, 'category_id' => $sourceCategory->id, 'name' => 'Source leaf']);
        $targetCategory = Category::create(['finance_scope_id' => $organization->id, 'name' => 'Target', 'type' => 'expense']);
        $target = SubCategory::create(['finance_scope_id' => $organization->id, 'category_id' => $targetCategory->id, 'name' => 'Target leaf']);
        $attributes = ['target_scope_id' => $organization->id, 'source_sub_category_id' => $source->id,
            'target_sub_category_id' => $target->id, 'mapping_type' => 'default', 'allocation_percent' => 100,
            'priority' => 0, 'created_by_user_id' => $owner->id];
        $first = \App\Models\FinanceCategoryMapping::create([...$attributes, 'effective_to' => '2026-11-01']);
        $second = \App\Models\FinanceCategoryMapping::create([...$attributes, 'effective_from' => '2026-11-02']);
        $restricted = app(TimezoneChangePreview::class)->handle($organization, $owner, 'America/Los_Angeles');
        $this->assertSame([['code' => 'restricted_dependency_exception']], $restricted['exceptions']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $projectScope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $projectRole = \App\Models\Role::create(['finance_scope_id' => $projectScope->id, 'name' => 'dst-preview-project', 'guard_name' => 'web']);
        $projectRole->givePermissionTo('reports.categories.view');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $projectScope, $projectRole->id);
        $restricted = app(TimezoneChangePreview::class)->handle($organization, $owner, 'America/Los_Angeles');
        $this->assertSame([['code' => 'restricted_dependency_exception']], $restricted['exceptions']);
        \App\Models\RoleCategoryPermission::create(['role_id' => $projectRole->id, 'sub_category_id' => $source->id]);
        $preview = app(TimezoneChangePreview::class)->handleForApply($organization, $owner, 'America/Los_Angeles');
        $this->assertContains(['code' => 'mapping_overlap', 'entity_type' => 'finance_category_mapping',
            'entity_ids' => [$first->id, $second->id], 'source_sub_category_id' => $source->id], $preview['exceptions']);
        $this->assertSame('2026-11-02', $second->fresh()->effective_from->toDateString());
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $stored = $registry->create($organization, $owner, 'America/Los_Angeles');
        $this->assertSame($stored['preview_id'], $registry->read($stored['preview_id'], $owner)['preview_id']);
    }

    public function test_preview_detects_settlement_period_collision_after_dst_projection(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = \App\Models\FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id,
            'created_by_user_id' => $owner->id, 'name' => 'DST settlement team', 'code' => 'DST-SETTLEMENT',
            'status' => 'active', 'business_timezone' => 'America/Phoenix']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $scope->id, 'name' => 'DST manager',
            'slug' => 'dst-manager', 'guard_name' => 'web']);
        $role->givePermissionTo('teams.update');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $scope, $role->id);
        $first = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $scope->id,
            'period_start' => '2026-11-01', 'period_end' => '2026-11-01', 'status' => 'closed']);
        $second = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $scope->id,
            'period_start' => '2026-11-02', 'period_end' => '2026-11-02', 'status' => 'closed']);
        $inverted = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $scope->id,
            'period_start' => '2026-11-04', 'period_end' => '2026-11-03', 'status' => 'draft']);
        DB::table('team_settlement_batches')->where('id', $inverted->id)->update(['period_slot' => $inverted->id]);

        $visible = app(TimezoneChangePreview::class)->handle($scope, $owner, 'America/Los_Angeles');
        $this->assertArrayNotHasKey('team_settlement_batches', $visible['counts']);
        $this->assertContains(['code' => 'restricted_dependency_exception'], $visible['exceptions']);
        $preview = app(TimezoneChangePreview::class)->handleForApply($scope, $owner, 'America/Los_Angeles');
        $this->assertContains(['code' => 'settlement_period_collision', 'entity_type' => 'team_settlement_batch',
            'entity_ids' => [$first->id, $second->id], 'period_start' => '2026-11-01', 'period_end' => '2026-11-01'], $preview['exceptions']);
        $this->assertContains(['code' => 'settlement_period_inverted', 'entity_type' => 'team_settlement_batch',
            'entity_id' => $inverted->id], $preview['exceptions']);
        $this->assertContains(['code' => 'period_slot_not_published', 'entity_type' => 'team_settlement_batch',
            'entity_id' => $inverted->id], $preview['exceptions']);
        $this->assertSame('2026-11-02', $second->fresh()->period_start->toDateString());
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $stored = $registry->create($scope, $owner, 'America/Los_Angeles');
        $this->assertSame($stored['preview_id'], $registry->read($stored['preview_id'], $owner)['preview_id']);
    }

    public function test_preview_detects_partially_overlapping_closed_settlement_periods_after_dst_projection(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = \App\Models\FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id,
            'created_by_user_id' => $owner->id, 'name' => 'DST overlap team', 'code' => 'DST-OVERLAP',
            'status' => 'active', 'business_timezone' => 'America/Phoenix']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $scope->id, 'name' => 'DST overlap manager',
            'slug' => 'dst-overlap-manager', 'guard_name' => 'web']);
        $role->givePermissionTo('teams.update');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $scope, $role->id);
        $first = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $scope->id,
            'period_start' => '2026-10-31', 'period_end' => '2026-11-01', 'status' => 'closed']);
        $second = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $scope->id,
            'period_start' => '2026-11-02', 'period_end' => '2026-11-03', 'status' => 'closed']);
        $third = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $scope->id,
            'period_start' => '2026-11-04', 'period_end' => '2026-11-05', 'status' => 'closed']);

        $preview = app(TimezoneChangePreview::class)->handleForApply($scope, $owner, 'America/Los_Angeles');

        $overlaps = array_values(array_filter($preview['exceptions'], fn (array $exception): bool => $exception['code'] === 'settlement_period_overlap'));
        $this->assertSame([['code' => 'settlement_period_overlap', 'entity_type' => 'team_settlement_batch',
            'entity_ids' => [$first->id, $second->id]]], $overlaps);
        $this->assertSame('2026-11-02', $second->fresh()->period_start->toDateString());
        $this->assertSame('2026-11-04', $third->fresh()->period_start->toDateString());
    }

    public function test_project_owner_needs_financial_permissions_and_category_access_for_preview(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id,
            'name' => 'Private preview project', 'code' => 'PRIVATE-PREVIEW']);
        $scope = $project->financeScope;
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $account = Account::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'created_by_user_id' => $owner->id, 'name' => 'Private account', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'name' => 'Private category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'category_id' => $category->id, 'name' => 'Private leaf']);
        Transaction::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'created_by_user_id' => $owner->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'name' => 'Private transaction',
            'type' => 'expense', 'status' => 'settled', 'amount' => '100', 'transaction_date' => '2026-12-17']);
        $preview = app(TimezoneChangePreview::class);
        try {
            $preview->handle($scope, $owner, 'America/Los_Angeles');
            $this->fail('Project ownership alone must not reveal financial preview data.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        }
        $role = \App\Models\Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'name' => 'private-preview-role', 'slug' => 'private-preview-role', 'guard_name' => 'web']);
        $role->givePermissionTo(['projects.update', 'transactions.view', 'accounts.view']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $scope, $role->id);
        try {
            $preview->handle($scope, $owner, 'America/Los_Angeles');
            $this->fail('Project category grants must also restrict financial preview data.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        }
        \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $this->assertSame(1, $preview->handle($scope, $owner, 'America/Los_Angeles')['counts']['transactions']);
    }

    public function test_preview_reports_an_inverted_project_period(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id,
            'name' => 'Inverted period', 'code' => 'INVERTED-PERIOD']);
        $scope = $project->financeScope;
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'name' => 'period-manager', 'slug' => 'period-manager', 'guard_name' => 'web']);
        $role->givePermissionTo('projects.update');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $scope, $role->id);
        $project->update(['starts_at' => '2026-12-18', 'ends_at' => '2026-12-17']);
        $preview = app(TimezoneChangePreview::class)->handle($scope, $owner, 'America/Los_Angeles');
        $this->assertContains(['code' => 'project_period_inverted', 'entity_type' => 'project', 'entity_id' => $project->id], $preview['exceptions']);
    }

    private function fixture(): array
    {
        $user = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Preview account', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Preview category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Preview leaf']);
        $transaction = Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'name' => 'Preview transaction',
            'type' => 'expense', 'status' => 'settled', 'amount' => '100', 'transaction_date' => '2026-12-17']);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Preview goal', 'target_amount' => '100', 'target_date' => '2026-12-17']);
        return [$user, $scope, $transaction, $goal];
    }
}
