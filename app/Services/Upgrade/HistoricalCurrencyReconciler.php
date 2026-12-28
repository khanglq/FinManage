<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Scopes\ScopeCurrencyBackfill;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Adds operator confirmation and current authorization to the existing audited backfill. */
final class HistoricalCurrencyReconciler
{
    private readonly Closure $lockedPermission;

    public function __construct(private readonly ConnectionInterface $connection,
        private readonly ScopeCurrencyBackfill $backfill, callable $lockedPermission)
    {
        $this->lockedPermission = Closure::fromCallable($lockedPermission);
    }

    public function inspect(FinanceScope $scope, array $evidence = []): array
    {
        $this->assertEvidence($evidence);
        return $this->backfill->inspect($scope, $evidence);
    }

    public function apply(FinanceScope $scope, User $actor, array $preview, string $confirmedCurrency, string $runKey): array
    {
        if ((int) ($preview['scope_id'] ?? 0) !== (int) $scope->getKey()
            || ! is_string($preview['currency'] ?? null) || $preview['currency'] === ''
            || $preview['currency'] !== $confirmedCurrency || ($preview['exceptions'] ?? null) !== []
            || $runKey === '' || strlen($runKey) > 100 || ! is_array($preview['goal_evidence'] ?? null)) {
            throw new RuntimeException('Currency review or explicit confirmation is incomplete.');
        }
        $this->assertEvidence($preview['goal_evidence']);
        if (DB::connection() !== $this->connection) {
            throw new RuntimeException('The upgrade and backfill database connections do not match.');
        }

        return $this->connection->transaction(function () use ($scope, $actor, $preview, $runKey): array {
            $activeActor = $this->connection->table('users')->where('id', (int) $actor->getKey())
                ->where('status', 'active')->whereNull('deleted_at')->lockForUpdate()->first(['id']);
            if (! $activeActor || ! $actor->can('settings.application.update') || ! ($this->lockedPermission)($actor)) {
                throw new RuntimeException('The confirming actor is inactive or lacks permission.');
            }
            $current = $this->connection->table('finance_scopes')->where('id', $scope->getKey())
                ->lockForUpdate()->first(['status', 'deleted_at', 'active_change_id', 'currency_code']);
            if (! $current || $current->status !== 'active' || $current->deleted_at !== null
                || $current->active_change_id !== null || $current->currency_code !== null) {
                throw new RuntimeException('The scope changed or requires manual currency review.');
            }
            $this->assertEvidence($preview['goal_evidence']);
            $result = $this->backfill->apply($scope, $actor, $runKey, $preview);
            if (($result['status'] ?? null) !== 'applied') {
                throw new RuntimeException('Currency reconciliation did not complete.');
            }
            return $result;
        });
    }

    private function assertEvidence(array $evidence): void
    {
        if (! array_is_list($evidence)) throw new RuntimeException('Goal evidence must be a list.');
        foreach ($evidence as $proof) {
            $source = is_array($proof) && is_string($proof['source'] ?? null) ? realpath($proof['source']) : false;
            $expected = is_array($proof) ? ($proof['source_sha256'] ?? null) : null;
            if (! $source || ! is_file($source) || ! is_readable($source) || ! is_string($expected)
                || ! preg_match('/^[a-f0-9]{64}$/D', $expected)) {
                throw new RuntimeException('Goal evidence is missing or invalid.');
            }
            $actual = hash_file('sha256', $source);
            if ($actual === false || ! hash_equals($expected, $actual)) {
                throw new RuntimeException('Goal evidence is missing or has changed.');
            }
        }
    }
}
