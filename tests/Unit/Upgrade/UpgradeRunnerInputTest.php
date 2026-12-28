<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Services\Upgrade\UpgradeRunner;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class UpgradeRunnerInputTest extends TestCase
{
    public function test_quoted_paths_with_spaces_are_read_as_literal_paths(): void
    {
        $root = dirname(__DIR__, 3);
        require_once $root.'/app/Services/Upgrade/UpgradeRunner.php';
        $runner = new UpgradeRunner(new SQLiteConnection(new PDO('sqlite::memory:')), $root);
        $method = new ReflectionMethod(UpgradeRunner::class, 'inputPath');
        self::assertSame('C:\\My Backups\\db.sql', $method->invoke($runner, ' "C:\\My Backups\\db.sql" '));
        self::assertSame('/home/user/my backups/db.sql', $method->invoke($runner, "'/home/user/my backups/db.sql'"));
        self::assertSame("/home/user/owner's backup.sql", $method->invoke($runner, "/home/user/owner's backup.sql"));
        self::assertSame('', $method->invoke($runner, '   '));
    }
}
