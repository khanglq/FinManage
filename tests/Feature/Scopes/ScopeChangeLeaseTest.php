<?php

namespace Tests\Feature\Scopes;

use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\ScopeChangeLease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class ScopeChangeLeaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_epoch_cannot_write_and_batch_and_checkpoint_roll_back_together(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $runId = DB::table('migration_runs')->insertGetId(['run_key' => (string) Str::uuid(),
            'run_type' => 'timezone_change', 'status' => 'applying', 'rule_version' => 'timezone-1',
            'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $runId]);
        $leases = app(ScopeChangeLease::class);
        $epoch = $leases->claim($scope->id, $runId, 60);
        $this->assertSame(1, $epoch);
        $leases->renew($scope->id, $runId, $epoch, 120);
        $this->assertSame($epoch, (int) DB::table('migration_runs')->where('id', $runId)->value('lease_epoch'));
        try {
            $leases->claim($scope->id, $runId, 60);
            $this->fail('Another worker must not take an active lease.');
        } catch (ConflictHttpException) {
            $this->assertTrue(true);
        }
        $leases->execute($scope->id, $runId, $epoch, function () use ($runId): void {
            DB::table('migration_runs')->where('id', $runId)->update(['checkpoint' => 'one']);
        });
        try {
            $leases->execute($scope->id, $runId, $epoch, function () use ($scope, $runId): void {
                DB::table('finance_scopes')->where('id', $scope->id)->update(['name' => 'partial']);
                DB::table('migration_runs')->where('id', $runId)->update(['checkpoint' => 'two']);
                throw new \RuntimeException('Injected batch fault');
            });
            $this->fail('Batch failure must roll back.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected batch fault', $exception->getMessage());
        }
        $this->assertNotSame('partial', $scope->fresh()->name);
        $this->assertSame('one', DB::table('migration_runs')->where('id', $runId)->value('checkpoint'));
        DB::table('migration_runs')->where('id', $runId)->update(['lease_until' => '2000-01-01 00:00:00']);
        $newEpoch = $leases->claim($scope->id, $runId, 60);
        $this->assertSame(2, $newEpoch);
        try {
            $leases->renew($scope->id, $runId, $epoch, 120);
            $this->fail('An old worker cannot renew a replacement lease.');
        } catch (ConflictHttpException) {
            $this->assertTrue(true);
        }
        try {
            $leases->execute($scope->id, $runId, $epoch, fn () => DB::table('migration_runs')->where('id', $runId)->update(['checkpoint' => 'stale']));
            $this->fail('An old worker must be fenced.');
        } catch (ConflictHttpException) {
            $this->assertSame('one', DB::table('migration_runs')->where('id', $runId)->value('checkpoint'));
        }
        $leases->execute($scope->id, $runId, $newEpoch, fn () => DB::table('migration_runs')->where('id', $runId)->update(['checkpoint' => 'two']));
        $this->assertSame('two', DB::table('migration_runs')->where('id', $runId)->value('checkpoint'));
        try {
            $leases->execute($scope->id, $runId, $newEpoch, function () use ($scope, $runId): void {
                DB::table('finance_scopes')->where('id', $scope->id)->update(['name' => 'expired-partial']);
                DB::table('migration_runs')->where('id', $runId)->update(['checkpoint' => 'expired', 'lease_until' => '2000-01-01 00:00:00']);
            });
            $this->fail('An expired lease must not commit its batch.');
        } catch (ConflictHttpException) {
            $this->assertNotSame('expired-partial', $scope->fresh()->name);
            $this->assertSame('two', DB::table('migration_runs')->where('id', $runId)->value('checkpoint'));
        }
    }
}
