<?php

namespace Tests\Feature\Reports;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Reports\TransactionCategoryOverrideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TransactionCategoryOverrideTest extends TestCase
{
    use RefreshDatabase;

    public function test_override_respects_both_project_and_organization_scope_fences(): void
    {
        $fixture = $this->fixture();
        $service = app(TransactionCategoryOverrideService::class);
        $projectScope = $fixture['project']->financeScope;
        $org = $fixture['organization'];
        $projectRevision = (int) $projectScope->fresh()->data_revision;
        $orgRevision = (int) $org->fresh()->data_revision;
        $override = $service->setOverride($fixture['transaction'], $org, $fixture['firstTarget'], $fixture['actor']);
        $this->assertSame($projectRevision + 1, (int) $projectScope->fresh()->data_revision);
        $this->assertSame($orgRevision + 1, (int) $org->fresh()->data_revision);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'override-project-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $projectScope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $projectScope->id)->update(['active_change_id' => $run]);
        foreach ([fn () => $service->setOverride($fixture['transaction'], $org, $fixture['secondTarget'], $fixture['actor']),
            fn () => $service->clearOverride($fixture['transaction'], $org, $fixture['actor'])] as $write) {
            try {
                $write();
                $this->fail('An override must wait while either linked scope is being converted.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertSame($fixture['firstTarget']->id, $override->fresh()->target_sub_category_id);
        }
    }

    public function test_transaction_category_override_schema_supports_one_override_per_target_scope(): void
    {
        $this->assertTrue(Schema::hasTable('transaction_category_overrides'));
        $this->assertTrue(Schema::hasColumns('transaction_category_overrides', [
            'transaction_id',
            'target_scope_id',
            'target_sub_category_id',
            'created_by_user_id',
        ]));
    }

    public function test_override_is_upserted_for_one_target_scope_without_changing_local_category(): void
    {
        $fixture = $this->fixture();
        $service = app(TransactionCategoryOverrideService::class);

        $override = $service->setOverride(
            $fixture['transaction'],
            $fixture['organization'],
            $fixture['firstTarget'],
            $fixture['actor'],
            'Tạo override',
        );
        $updated = $service->setOverride(
            $fixture['transaction'],
            $fixture['organization'],
            $fixture['secondTarget'],
            $fixture['actor'],
            'Đổi override',
        );

        $this->assertSame($override->id, $updated->id);
        $this->assertSame($fixture['secondTarget']->id, $updated->target_sub_category_id);
        $this->assertSame(
            $fixture['source']->id,
            $fixture['transaction']->refresh()->sub_category_id,
        );
        $this->assertDatabaseCount('transaction_category_overrides', 1);

        $service->clearOverride($fixture['transaction'], $fixture['organization'], $fixture['actor'], 'Bỏ override');
        $this->assertDatabaseCount('transaction_category_overrides', 0);
        $revisions = DB::table('finance_reporting_revisions')->where('entity_type', 'override')
            ->where('entity_id', $override->id)->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'deleted'], $revisions->pluck('action')->all());
        $this->assertSame(['Tạo override', 'Đổi override', 'Bỏ override'], $revisions->pluck('reason')->all());
        $this->assertSame($fixture['actor']->id, $revisions[2]->actor_user_id);
        $this->assertNull($revisions[2]->after_state);
        $this->assertSame($fixture['secondTarget']->id, json_decode($revisions[2]->before_state, true)['target_sub_category_id']);
    }

    public function test_override_rejects_a_target_outside_the_parent_organization(): void
    {
        $fixture = $this->fixture();
        $otherOrganization = FinanceScope::query()->create([
            'type' => 'organization',
            'name' => 'Other Organization',
            'code' => 'other-organization',
            'status' => 'active',
            'owner_user_id' => $fixture['actor']->id,
        ]);
        $invalidTarget = $this->subCategory('Invalid target', scope: $otherOrganization);

        $this->expectException(ValidationException::class);

        app(TransactionCategoryOverrideService::class)->setOverride(
            $fixture['transaction'],
            $fixture['organization'],
            $invalidTarget,
            $fixture['actor'],
        );
    }

    public function test_override_rejects_opposite_direction(): void
    {
        $fixture = $this->fixture();
        $fixture['firstTarget']->category->update(['type' => 'income']);
        try {
            app(TransactionCategoryOverrideService::class)->setOverride(
                $fixture['transaction'], $fixture['organization'], $fixture['firstTarget'], $fixture['actor'],
            );
            $this->fail('Opposite transaction and target directions must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('target_sub_category_id', $exception->errors());
        }
        $this->assertDatabaseCount('transaction_category_overrides', 0);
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
        $firstTarget = $this->subCategory('Human Resources', scope: $organization);
        $secondTarget = $this->subCategory('Marketing', scope: $organization);
        $account = Account::create([
            'created_by_user_id' => $actor->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
        ]);
        $transaction = Transaction::create([
            'created_by_user_id' => $actor->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $source->id,
            'project_sub_category_id' => $source->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Project expense',
            'amount' => '125.000',
            'transaction_date' => '2026-07-10',
        ]);

        return compact(
            'actor',
            'project',
            'organization',
            'source',
            'firstTarget',
            'secondTarget',
            'transaction',
        );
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
