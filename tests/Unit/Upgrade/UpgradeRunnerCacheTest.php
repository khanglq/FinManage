<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Services\Upgrade\UpgradeRunner;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Container\Container;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Application;
use PDO;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class UpgradeRunnerCacheTest extends TestCase
{
    #[RunInSeparateProcess]
    public function test_config_cache_created_after_bootstrap_invalidates_environment_check(): void
    {
        $root = dirname(__DIR__, 3);
        $time = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Ymd-His');
        $run = $root.'/.local-work/runs/phpunit/oss-upgrade-cache/'.$time.'-test-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($run.'/bootstrap/cache', 0777, true));
        self::assertTrue(mkdir($run.'/config', 0777, true));
        file_put_contents($run.'/.env', "APP_ENV=testing\n");
        file_put_contents($run.'/config/database.php', "<?php return [];\n");
        file_put_contents($run.'/bootstrap/app.php', "<?php return null;\n");
        file_put_contents($run.'/VERSION', "0.1.4-alpha.1\n");
        putenv('APP_CONFIG_CACHE');
        unset($_ENV['APP_CONFIG_CACHE'], $_SERVER['APP_CONFIG_CACHE']);
        $app = new Application($run);
        Container::setInstance($app);
        $db = new SQLiteConnection(new PDO('sqlite::memory:'));
        require_once $root.'/app/Services/Upgrade/UpgradeRunner.php';
        $runner = new UpgradeRunner($db, $run);
        $method = new ReflectionMethod(UpgradeRunner::class, 'environmentHash');

        self::assertFalse($app->configurationIsCached());
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $method->invoke($runner));
        file_put_contents($run.'/bootstrap/cache/config.php', "<?php return [];\n");
        self::assertFalse($app->configurationIsCached(), 'Laravel retains the earlier cached result in memory.');
        self::assertNull($method->invoke($runner), 'A new cache file must stop a migration before it starts.');
    }
}
