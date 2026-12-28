<?php

namespace Tests\Feature\Reports;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Reports\CategoryMappingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CategoryMappingTest extends TestCase
{
    use RefreshDatabase;

    public function test_mapping_dates_use_organization_explicit_midnight_choice(): void
    {
        $fixture = $this->fixture();
        DB::table('finance_scopes')->where('id', $fixture['organization']->id)->update(['business_timezone' => 'America/Havana']);
        $service = app(CategoryMappingService::class);
        $mapping = $service->createMapping($fixture['source'], $fixture['organization'], $fixture['target'], $fixture['actor'],
            ['effective_from' => '2020-11-01', 'date_resolutions' => ['effective_from' => ['time' => '00:00:00', 'offset_seconds' => -18000]]]);
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'finance_category_mapping', 'entity_id' => $mapping->id,
            'field_key' => 'effective_from', 'instant_utc' => '2020-11-01 05:00:00.000000', 'origin_offset_seconds' => -18000]);
        $service->updateMapping($mapping, $fixture['target'], $fixture['actor'],
            ['effective_from' => '2020-11-01', 'effective_to' => '2020-11-01',
                'date_resolutions' => ['effective_to' => ['time' => '00:00:00', 'offset_seconds' => -14400]]]);
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'finance_category_mapping', 'entity_id' => $mapping->id,
            'field_key' => 'effective_to', 'instant_utc' => '2020-11-01 04:00:00.000000', 'origin_offset_seconds' => -14400]);
    }

    public function test_mapping_effective_dates_reject_an_obsolete_organization_version(): void
    {
        $fixture = $this->fixture();
        $service = app(CategoryMappingService::class);
        DB::table('finance_scopes')->where('id', $fixture['organization']->id)->update(['settings_version' => 1]);
        try {
            $service->createMapping($fixture['source'], $fixture['organization'], $fixture['target'], $fixture['actor'],
                ['effective_from' => '2026-12-01', 'scope_settings_version' => 0]);
            $this->fail('Stale mapping dates must not be interpreted in the new timezone.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('scope_settings_version', $error->errors());
        }
        $this->assertDatabaseCount('finance_category_mappings', 0);
        $mapping = $service->createMapping($fixture['source'], $fixture['organization'], $fixture['target'], $fixture['actor'],
            ['effective_from' => '2026-12-01', 'scope_settings_version' => 1]);
        try {
            $service->updateMapping($mapping, $fixture['target'], $fixture['actor'],
                ['effective_from' => '2026-12-02', 'scope_settings_version' => 0]);
            $this->fail('A stale update must not overwrite the effective date.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('scope_settings_version', $error->errors());
        }
        $this->assertSame('2026-12-01', $mapping->fresh()->effective_from->toDateString());
    }

    public function test_mapping_mutations_wait_for_the_linked_project_scope(): void
    {
        $fixture = $this->fixture();
        $service = app(CategoryMappingService::class);
        $scope = $fixture['project']->financeScope;
        $baseline = (int) $scope->fresh()->data_revision;
        $mapping = $service->createMapping($fixture['source'], $fixture['organization'], $fixture['target'], $fixture['actor']);
        $this->assertSame($baseline + 1, (int) $scope->fresh()->data_revision);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'mapping-project-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        foreach ([fn () => $service->createMapping($fixture['source'], $fixture['organization'], $fixture['target'], $fixture['actor']),
            fn () => $service->updateMapping($mapping, $fixture['target'], $fixture['actor']),
            fn () => $service->deleteMapping($mapping, $fixture['actor'])] as $write) {
            try {
                $write();
                $this->fail('Mapping writes must wait while the linked project is being converted.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertDatabaseHas('finance_category_mappings', ['id' => $mapping->id]);
        }
    }

    public function test_category_mapping_schema_supports_direct_effective_dated_mapping(): void
    {
        $this->assertTrue(Schema::hasTable('finance_category_mappings'));
        $this->assertTrue(Schema::hasColumns('finance_category_mappings', [
            'source_sub_category_id',
            'target_scope_id',
            'target_sub_category_id',
            'mapping_type',
            'allocation_percent',
            'priority',
            'effective_from',
            'effective_to',
            'created_by_user_id',
        ]));
    }

    public function test_mapping_connects_a_direct_child_project_category_without_mutating_transactions(): void
    {
        $fixture = $this->fixture();
        $transaction = Transaction::create([
            'created_by_user_id' => $fixture['actor']->id,
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'account_id' => $fixture['account']->id,
            'sub_category_id' => $fixture['source']->id,
            'project_sub_category_id' => $fixture['source']->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Project expense',
            'amount' => '125.000',
            'transaction_date' => '2026-07-10',
        ]);

        $mapping = app(CategoryMappingService::class)->createMapping(
            $fixture['source'],
            $fixture['organization'],
            $fixture['target'],
            $fixture['actor'],
            ['effective_from' => '2026-07-01', 'reason' => 'Tạo mapping'],
        );

        $this->assertSame($fixture['source']->id, $mapping->source_sub_category_id);
        $this->assertSame($fixture['organization']->id, $mapping->target_scope_id);
        $this->assertSame($fixture['target']->id, $mapping->target_sub_category_id);
        $this->assertSame('default', $mapping->mapping_type);
        $this->assertSame('100.00', $mapping->allocation_percent);
        $this->assertSame($fixture['source']->id, $transaction->refresh()->sub_category_id);
        $this->assertSame($fixture['project']->finance_scope_id, $transaction->finance_scope_id);
        $revision = DB::table('finance_reporting_revisions')->where('entity_type', 'mapping')->where('entity_id', $mapping->id)->sole();
        $this->assertSame('created', $revision->action);
        $this->assertSame('Tạo mapping', $revision->reason);
        $this->assertSame($fixture['actor']->id, $revision->actor_user_id);
        $this->assertNull($revision->before_state);
        $this->assertSame($mapping->id, json_decode($revision->after_state, true)['id']);
        app(CategoryMappingService::class)->deleteMapping($mapping, $fixture['actor'], 'Bỏ mapping');
        $this->assertDatabaseMissing('finance_category_mappings', ['id' => $mapping->id]);
        $deleted = DB::table('finance_reporting_revisions')->where('entity_type', 'mapping')
            ->where('entity_id', $mapping->id)->where('action', 'deleted')->sole();
        $this->assertSame('Bỏ mapping', $deleted->reason);
        $this->assertSame($fixture['actor']->id, $deleted->actor_user_id);
        $this->assertSame($mapping->id, json_decode($deleted->before_state, true)['id']);
        $this->assertNull($deleted->after_state);
        $this->assertSame($fixture['source']->id, $transaction->fresh()->sub_category_id);
    }

    public function test_mapping_rejects_wrong_source_target_and_overlapping_defaults(): void
    {
        $fixture = $this->fixture();
        $service = app(CategoryMappingService::class);

        $service->createMapping(
            $fixture['source'],
            $fixture['organization'],
            $fixture['target'],
            $fixture['actor'],
            ['effective_from' => '2026-07-01', 'effective_to' => '2026-07-31'],
        );

        try {
            $service->createMapping(
                $fixture['source'],
                $fixture['organization'],
                $fixture['target'],
                $fixture['actor'],
                ['effective_from' => '2026-07-15'],
            );
            $this->fail('Expected an overlapping default mapping to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mapping', $exception->errors());
        }

        $otherProject = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $fixture['actor']->id,
            'name' => 'Project outside target organization',
            'code' => 'OUTSIDE',
        ]);
        $otherOrganization = FinanceScope::query()->create([
            'type' => 'organization',
            'name' => 'Other Organization',
            'code' => 'other-organization',
            'status' => 'active',
            'owner_user_id' => $fixture['actor']->id,
        ]);
        $otherProject->financeScope()->update(['parent_scope_id' => $otherOrganization->id]);
        $outsideSource = $this->subCategory('Outside source', $otherProject);

        $this->expectException(ValidationException::class);
        $service->createMapping(
            $outsideSource,
            $fixture['organization'],
            $fixture['target'],
            $fixture['actor'],
        );
    }

    public function test_mapping_updates_respect_inclusive_boundaries_and_exclude_the_same_mapping(): void
    {
        $fixture = $this->fixture();
        $service = app(CategoryMappingService::class);
        $first = $service->createMapping($fixture['source'], $fixture['organization'], $fixture['target'], $fixture['actor'], [
            'effective_to' => '2026-11-30',
        ]);
        $second = $service->createMapping($fixture['source'], $fixture['organization'], $fixture['target'], $fixture['actor'], [
            'effective_from' => '2026-12-01',
        ]);
        $service->updateMapping($first, $fixture['target'], $fixture['actor'], ['effective_to' => '2026-11-30']);
        try {
            $service->updateMapping($second, $fixture['target'], $fixture['actor'], ['effective_from' => '2026-11-30']);
            $this->fail('Expected inclusive boundary overlap to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mapping', $exception->errors());
        }
        $this->assertSame('2026-12-01', $second->fresh()->effective_from->toDateString());
        $this->assertSame(2, \App\Models\FinanceCategoryMapping::query()->count());
    }

    public function test_mapping_rejects_opposite_direction_and_non_leaf_target(): void
    {
        $fixture = $this->fixture();
        $target = $fixture['target'];
        $target->category->update(['type' => 'income']);
        try {
            app(CategoryMappingService::class)->createMapping($fixture['source'], $fixture['organization'], $target, $fixture['actor']);
            $this->fail('Opposite category directions must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('target_sub_category_id', $exception->errors());
        }
        $target->category->update(['type' => 'expense']);
        SubCategory::create(['finance_scope_id' => $target->finance_scope_id, 'category_id' => $target->category_id,
            'parent_id' => $target->id, 'name' => 'Child', 'depth' => 2, 'path' => $target->path.'new/']);
        try {
            app(CategoryMappingService::class)->createMapping($fixture['source'], $fixture['organization'], $target, $fixture['actor']);
            $this->fail('A non-leaf target must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('target_sub_category_id', $exception->errors());
        }
        $this->assertDatabaseCount('finance_category_mappings', 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        $actor = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $actor->id,
            'name' => 'Project CRM',
            'code' => 'CRM',
        ]);
        $organization = $project->financeScope->parent;
        $source = $this->subCategory('Freelancer', $project);
        $target = $this->subCategory('Human Resources', scope: $organization);
        $account = Account::create([
            'created_by_user_id' => $actor->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
        ]);

        return compact('actor', 'project', 'organization', 'source', 'target', 'account');
    }

    private function subCategory(
        string $name,
        ?Project $project = null,
        ?FinanceScope $scope = null,
    ): SubCategory {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $scope?->id ?? $project?->finance_scope_id,
            'name' => "{$name} Category",
            'type' => 'expense',
            'is_active' => true,
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $scope?->id ?? $project?->finance_scope_id,
            'category_id' => $category->id,
            'name' => $name,
            'is_active' => true,
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return $subCategory;
    }
}
