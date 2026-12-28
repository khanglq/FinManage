<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Services\Upgrade\UpgradeRunner;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class UpgradeRunnerDiagnosticTest extends TestCase
{
    public function test_migration_failure_reports_only_a_known_migration_name(): void
    {
        $root = dirname(__DIR__, 3);
        require_once $root.'/app/Services/Upgrade/UpgradeRunner.php';
        $runner = new UpgradeRunner(new SQLiteConnection(new PDO('sqlite::memory:')), $root);
        $method = new ReflectionMethod(UpgradeRunner::class, 'lastReportedMigration');
        $pending = ['2026_12_23_000001_first', '2026_12_23_000002_second'];
        $output = "Running 2026_12_23_000001_first\nRunning 2026_12_23_000002_second\nsecret diagnostic data";
        self::assertSame('2026_12_23_000002_second', $method->invoke($runner, $output, $pending));
        self::assertNull($method->invoke($runner, 'secret diagnostic data', $pending));
    }
}
