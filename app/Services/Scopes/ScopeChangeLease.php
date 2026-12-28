<?php

namespace App\Services\Scopes;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Internal lease primitive; it does not itself prepare, publish or recover a change. */
final class ScopeChangeLease
{
    public function claim(int $scopeId, int $runId, int $seconds): int
    {
        if ($scopeId < 1 || $runId < 1 || $seconds < 1 || $seconds > 3600) throw new InvalidArgumentException('Invalid lease parameters.');

        return DB::transaction(function () use ($scopeId, $runId, $seconds): int {
            $this->lockScopeAndRun($scopeId, $runId);
            $query = DB::table('migration_runs')->where('id', $runId)->where('scope_id', $scopeId)
                ->whereIn('status', ['prepared', 'applying', 'verifying'])
                ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', DB::raw($this->clock())));
            $expires = $this->expiryExpression($seconds);
            if ($query->update(['lease_epoch' => DB::raw('lease_epoch + 1'), 'lease_until' => DB::raw($expires), 'updated_at' => now()]) !== 1) {
                throw new ConflictHttpException(__('lang.scope_change_in_progress'));
            }

            return (int) DB::table('migration_runs')->where('id', $runId)->value('lease_epoch');
        }, attempts: 3);
    }

    public function renew(int $scopeId, int $runId, int $epoch, int $seconds): void
    {
        if ($scopeId < 1 || $runId < 1 || $epoch < 1 || $seconds < 1 || $seconds > 3600) {
            throw new InvalidArgumentException('Invalid lease parameters.');
        }
        DB::transaction(function () use ($scopeId, $runId, $epoch, $seconds): void {
            $this->lockScopeAndRun($scopeId, $runId);
            $this->assertCurrent($scopeId, $runId, $epoch);
            DB::table('migration_runs')->where('id', $runId)->where('lease_epoch', $epoch)
                ->update(['lease_until' => DB::raw($this->expiryExpression($seconds)), 'updated_at' => now()]);
        }, attempts: 3);
    }

    public function execute(int $scopeId, int $runId, int $epoch, callable $batch): mixed
    {
        if ($scopeId < 1 || $runId < 1 || $epoch < 1) throw new InvalidArgumentException('Invalid lease token.');

        return DB::transaction(function () use ($scopeId, $runId, $epoch, $batch): mixed {
            $this->lockScopeAndRun($scopeId, $runId);
            $this->assertCurrent($scopeId, $runId, $epoch);
            $result = $batch();
            $this->lockScopeAndRun($scopeId, $runId);
            $this->assertCurrent($scopeId, $runId, $epoch);

            return $result;
        }, attempts: 3);
    }

    private function lockScopeAndRun(int $scopeId, int $runId): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::table('finance_scopes')->where('id', $scopeId)->update(['id' => DB::raw('id')]);
        }
        $scope = DB::table('finance_scopes')->where('id', $scopeId)->lockForUpdate()->first(['active_change_id']);
        $run = DB::table('migration_runs')->where('id', $runId)->lockForUpdate()->first(['scope_id']);
        if (! $scope || ! $run || (int) $scope->active_change_id !== $runId || (int) $run->scope_id !== $scopeId) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
    }

    private function assertCurrent(int $scopeId, int $runId, int $epoch): void
    {
        $valid = DB::table('migration_runs')->where('id', $runId)->where('scope_id', $scopeId)->where('lease_epoch', $epoch)
            ->whereIn('status', ['prepared', 'applying', 'verifying'])->where('lease_until', '>', DB::raw($this->clock()))->exists();
        if (! $valid) throw new ConflictHttpException(__('lang.scope_change_in_progress'));
    }

    private function clock(): string
    {
        return match (DB::getDriverName()) {
            'sqlite' => 'CURRENT_TIMESTAMP',
            'mysql' => 'CURRENT_TIMESTAMP(6)',
            default => throw new \LogicException('Unsupported lease database.'),
        };
    }

    private function expiryExpression(int $seconds): string
    {
        return match (DB::getDriverName()) {
            'sqlite' => "datetime('now', '+{$seconds} seconds')",
            'mysql' => "DATE_ADD(CURRENT_TIMESTAMP(6), INTERVAL {$seconds} SECOND)",
            default => throw new \LogicException('Unsupported lease database.'),
        };
    }
}
