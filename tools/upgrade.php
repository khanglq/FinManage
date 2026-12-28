<?php

declare(strict_types=1);

use App\Services\Upgrade\LegacyDatabaseInspector;
use App\Services\Upgrade\MigrationSafetyPolicy;
use App\Services\Upgrade\PostMigrationVerifier;
use App\Services\Upgrade\UpgradeRunner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__);
$arguments = array_slice($argv, 1);
if ($arguments === ['--help']) {
    echo "FinManage database upgrade\n\nUsage:\n  php tools/upgrade.php --check\n  php tools/upgrade.php\n";
    exit(0);
}
if ($arguments !== [] && $arguments !== ['--check']) {
    fwrite(STDERR, "Unsupported option. Run php tools/upgrade.php --help.\n");
    exit(2);
}
if ($arguments === [] && (! function_exists('stream_isatty') || ! stream_isatty(STDIN))) {
    fwrite(STDERR, "An interactive terminal is required for an upgrade. Use --check for a read-only inspection.\n");
    exit(2);
}
foreach (['vendor/autoload.php', 'artisan', 'bootstrap/app.php', 'VERSION'] as $required) {
    if (! is_file($root.'/'.$required) || ! is_readable($root.'/'.$required)) {
        fwrite(STDERR, "Application prerequisites are missing; no changes were made.\n");
        exit(2);
    }
}
if (PHP_VERSION_ID < 80300 || trim((string) file_get_contents($root.'/VERSION')) !== '0.1.4-alpha.1') {
    fwrite(STDERR, "This tool requires PHP 8.3 or newer and FinManage 0.1.4-alpha.1.\n");
    exit(2);
}
if ((getenv('APP_CONFIG_CACHE') !== false && trim((string) getenv('APP_CONFIG_CACHE')) !== '')
    || is_file($root.'/bootstrap/cache/config.php')) {
    fwrite(STDERR, "Cached configuration requires manual review before using this tool; it was not modified.\n");
    exit(2);
}

// The inspection process must not write session, cache or application log files.
foreach (['CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'stderr'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}

try {
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    if ($app->configurationIsCached()) {
        fwrite(STDERR, "Cached configuration requires manual review before using this tool; it was not modified.\n");
        exit(2);
    }
    $app->make(Kernel::class)->bootstrap();
    if ($app->configurationIsCached() || is_file($app->getCachedConfigPath())) {
        fwrite(STDERR, "Cached configuration requires manual review before using this tool; no upgrade was started.\n");
        exit(2);
    }
    $connection = DB::connection();
    $driver = $connection->getDriverName();
    if ($driver !== 'mysql') {
        fwrite(STDERR, "Unsupported database driver: ".$driver.". This upgrade path requires MariaDB 11.4.\n");
        exit(2);
    }
    $versionRow = $connection->selectOne('SELECT VERSION() AS server_version, DATABASE() AS database_name');
    $version = (string) ($versionRow->server_version ?? '');
    $database = (string) ($versionRow->database_name ?? '');
    if (! preg_match('/^11\\.4\\.\\d+[^\\s]*-MariaDB(?:[-+].*)?$/i', $version) || $database === '') {
        fwrite(STDERR, "Unsupported or unidentified database server. This upgrade path requires MariaDB 11.4.\n");
        exit(2);
    }
    $configuredHost = $connection->getConfig('host');
    $configuredPort = $connection->getConfig('port');
    if (! is_string($configuredHost) || $configuredHost === '' || preg_match('/[\\x00-\\x1f\\x7f]/', $configuredHost.$database)) {
        fwrite(STDERR, "The target database cannot be identified safely.\n");
        exit(2);
    }
    $inspect = static function () use ($root, $connection): array {
        $files = glob($root.'/database/migrations/*.php');
        if ($files === false) throw new RuntimeException('Migration listing failed.');
        $names = [];
        $hashes = [];
        foreach ($files as $file) {
            $name = basename($file, '.php');
            $hash = hash_file('sha256', $file);
            if ($hash === false) throw new RuntimeException('Migration file unreadable.');
            $names[] = $name;
            $hashes[$name] = $hash;
        }
        $report = (new LegacyDatabaseInspector($connection))->inspect($names);
        // A fresh database is handled by the installation guide; no upgrade migration runs there.
        if ($report['state'] !== 'fresh') {
            $report['issues'] = array_merge($report['issues'], MigrationSafetyPolicy::forV014()->issues($report['pending'], $hashes));
        }
        if ($report['state'] === 'current') {
            $report['issues'] = array_merge($report['issues'], (new PostMigrationVerifier($connection))->issues());
        }
        if ($report['issues'] !== []) $report['state'] = 'blocked';
        $report['notes'] = [];
        $schema = $connection->getSchemaBuilder();
        foreach (['budgets' => 'budgets_period_scope_key_unique',
            'team_settlement_batches' => 'team_settlement_batches_scope_period_unique'] as $table => $name) {
            if (! $schema->hasTable($table)) continue;
            foreach ($schema->getIndexes($table) as $index) {
                if ($index['name'] === $name) $report['notes'][] = 'legacy_index_present:'.$name;
            }
        }
        if ($schema->hasTable('budgets')) {
            foreach ($schema->getColumns('budgets') as $column) {
                if ($column['name'] === 'sub_category_id' && ! $column['nullable']) {
                    $report['notes'][] = 'budgets_sub_category_id_is_not_nullable';
                }
            }
        }
        $report['file_digest'] = hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR));
        return $report;
    };
    $report = $inspect();

    echo "FinManage 0.1.4-alpha.1 - read-only database inspection\n";
    echo 'Database: '.$database.' @ '.$configuredHost.($configuredPort ? ':'.$configuredPort : '')."\n";
    echo 'Server: '.$version."\n";
    echo 'State: '.$report['state']."\n";
    echo 'Pending migrations: '.count($report['pending'])."\n";
    foreach ($report['pending'] as $name) echo '  - '.$name."\n";
    foreach ($report['issues'] as $issue) echo '  ! '.$issue."\n";
    foreach ($report['notes'] as $note) echo '  i '.$note."\n";
    if ($report['state'] === 'fresh') {
        echo "This database is empty. Follow the fresh installation guide; this tool does not seed it.\n";
    } else {
        echo "Historical currency and timezone require further checks after migration.\n";
    }
    if ($arguments === ['--check']) exit($report['state'] === 'blocked' ? 2 : 0);

    exit((new UpgradeRunner($connection, $root))->run($report, $inspect, $database));
} catch (Throwable $error) {
    // Database exception messages may contain credentials or financial information.
    $message = $arguments === ['--check']
        ? 'Inspection could not be completed. No upgrade was started.'
        : 'Upgrade stopped. Migrations or scope updates may have completed; inspect the ledger and data before retrying.';
    fwrite(STDERR, $message.' ('.get_class($error).")\n");
    exit(1);
}
