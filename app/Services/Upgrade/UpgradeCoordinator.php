<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use Closure;

/** Keeps checks and confirmation ahead of all upgrade writers. */
final class UpgradeCoordinator
{
    private readonly Closure $inspect;
    private readonly Closure $confirm;
    private readonly Closure $migrate;
    private readonly Closure $reconcile;

    public function __construct(callable $inspect, callable $confirm, callable $migrate, callable $reconcile)
    {
        $this->inspect = Closure::fromCallable($inspect);
        $this->confirm = Closure::fromCallable($confirm);
        $this->migrate = Closure::fromCallable($migrate);
        $this->reconcile = Closure::fromCallable($reconcile);
    }

    /** @return array{exit: int, stage: string, report: array} */
    public function run(bool $checkOnly): array
    {
        $before = ($this->inspect)();
        if (($before['state'] ?? 'blocked') === 'blocked') {
            return ['exit' => 2, 'stage' => 'blocked', 'report' => $before];
        }
        if ($checkOnly) {
            return ['exit' => 0, 'stage' => 'checked', 'report' => $before];
        }
        if (($before['state'] ?? '') === 'fresh') {
            return ['exit' => 2, 'stage' => 'fresh_install', 'report' => $before];
        }
        if (! ($this->confirm)($before)) {
            return ['exit' => 2, 'stage' => 'not_confirmed', 'report' => $before];
        }
        $rechecked = ($this->inspect)();
        if ($rechecked !== $before) {
            return ['exit' => 2, 'stage' => 'preflight_changed', 'report' => $rechecked];
        }
        if ($before['pending'] !== []) {
            $migrationExit = ($this->migrate)($before);
            if ($migrationExit !== 0) {
                return ['exit' => $migrationExit === 2 ? 2 : 1, 'stage' => 'migration_failed', 'report' => $before];
            }
        }
        $after = ($this->inspect)();
        if (($after['state'] ?? '') !== 'current' || ($after['pending'] ?? null) !== []
            || ($after['file_digest'] ?? null) !== ($before['file_digest'] ?? null)) {
            return ['exit' => 2, 'stage' => 'migration_unverified', 'report' => $after];
        }
        if (! ($this->reconcile)()) {
            return ['exit' => 2, 'stage' => 'reconciliation_incomplete', 'report' => $after];
        }

        return ['exit' => 0, 'stage' => 'complete', 'report' => $after];
    }
}
