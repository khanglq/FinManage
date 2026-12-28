<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Services\Upgrade\UpgradeCoordinator;
use PHPUnit\Framework\TestCase;

final class UpgradeCoordinatorTest extends TestCase
{
    private function coordinator(callable $inspect, callable $confirm, callable $migrate, callable $reconcile): UpgradeCoordinator
    {
        $path = dirname(__DIR__, 3).'/app/Services/Upgrade/UpgradeCoordinator.php';
        self::assertFileExists($path, 'The OSS upgrade coordinator must exist.');
        require_once $path;

        return new UpgradeCoordinator($inspect, $confirm, $migrate, $reconcile);
    }

    public function test_check_only_never_confirms_or_calls_any_writer(): void
    {
        $calls = [];
        $service = $this->coordinator(
            static fn () => ['state' => 'upgrade', 'pending' => ['002'], 'issues' => []],
            static function () use (&$calls) { $calls[] = 'confirm'; return true; },
            static function () use (&$calls) { $calls[] = 'migrate'; return 0; },
            static function () use (&$calls) { $calls[] = 'reconcile'; return true; },
        );
        self::assertSame(0, $service->run(true)['exit']);
        self::assertSame([], $calls);
    }

    public function test_refusal_or_fresh_database_never_starts_migration(): void
    {
        $calls = [];
        $service = $this->coordinator(
            static fn () => ['state' => 'upgrade', 'pending' => ['002'], 'issues' => []],
            static fn () => false,
            static function () use (&$calls) { $calls[] = 'migrate'; return 0; },
            static function () use (&$calls) { $calls[] = 'reconcile'; return true; },
        );
        self::assertSame(2, $service->run(false)['exit']);
        $fresh = $this->coordinator(static fn () => ['state' => 'fresh', 'pending' => ['001'], 'issues' => []],
            static fn () => true, static function () use (&$calls) { $calls[] = 'migrate'; return 0; }, static fn () => true);
        self::assertSame(2, $fresh->run(false)['exit']);
        self::assertSame([], $calls);
    }

    public function test_migration_failure_or_changed_preflight_stops_before_reconciliation(): void
    {
        $calls = [];
        $service = $this->coordinator(
            static fn () => ['state' => 'upgrade', 'pending' => ['002'], 'issues' => []],
            static fn () => true,
            static function () use (&$calls) { $calls[] = 'migrate'; return 1; },
            static function () use (&$calls) { $calls[] = 'reconcile'; return true; },
        );
        self::assertSame(1, $service->run(false)['exit']);
        self::assertSame(['migrate'], $calls);

        $count = 0;
        $changed = $this->coordinator(static function () use (&$count) {
            return ['state' => 'upgrade', 'pending' => [++$count === 1 ? '002' : '003'], 'issues' => []];
        }, static fn () => true, static function () use (&$calls) { $calls[] = 'unexpected'; return 0; }, static fn () => true);
        self::assertSame(2, $changed->run(false)['exit']);
        self::assertSame(['migrate'], $calls);
    }

    public function test_reconciliation_starts_only_after_migration_is_verified(): void
    {
        $calls = [];
        $count = 0;
        $service = $this->coordinator(static function () use (&$count) {
            return ++$count < 3 ? ['state' => 'upgrade', 'pending' => ['002'], 'issues' => []]
                : ['state' => 'current', 'pending' => [], 'issues' => []];
        }, static fn () => true,
            static function () use (&$calls) { $calls[] = 'migrate'; return 0; },
            static function () use (&$calls) { $calls[] = 'reconcile'; return true; });
        self::assertSame(0, $service->run(false)['exit']);
        self::assertSame(['migrate', 'reconcile'], $calls);
    }

    public function test_changed_migration_files_after_migration_block_reconciliation(): void
    {
        $count = 0;
        $calls = [];
        $service = $this->coordinator(static function () use (&$count) {
            return ++$count < 3 ? ['state' => 'upgrade', 'pending' => ['002'], 'file_digest' => 'before']
                : ['state' => 'current', 'pending' => [], 'file_digest' => 'after'];
        }, static fn () => true, static fn () => 0,
            static function () use (&$calls) { $calls[] = 'reconcile'; return true; });

        self::assertSame('migration_unverified', $service->run(false)['stage']);
        self::assertSame([], $calls);
    }

    public function test_precondition_failure_before_migration_returns_operator_action_code(): void
    {
        $calls = [];
        $service = $this->coordinator(static fn () => ['state' => 'upgrade', 'pending' => ['002']],
            static fn () => true, static fn () => 2,
            static function () use (&$calls) { $calls[] = 'reconcile'; return true; });

        self::assertSame(2, $service->run(false)['exit']);
        self::assertSame([], $calls);
    }
}
