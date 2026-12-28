<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Scopes\BusinessTimezone;
use App\Services\Scopes\ScopeCurrencyBackfill;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Interactive upgrade orchestration. The CLI verifies the engine before constructing this class. */
final class UpgradeRunner
{
    public function __construct(private readonly ConnectionInterface $db, private readonly string $root) {}

    /** @param callable(): array $inspect */
    public function run(array $initial, callable $inspect, string $database): int
    {
        if ($initial['state'] === 'blocked') return 2;
        if ($initial['state'] === 'fresh') {
            echo "This is an empty database. Follow the fresh installation instructions instead.\n";
            return 2;
        }
        echo "Stop all application writers, workers and schedulers for the entire upgrade.\n";
        echo "Pending migrations may change database structure and data. MariaDB DDL may commit independently.\n";
        $backup = $this->inputPath($this->ask('Path to an existing, independently verified SQL backup (blank cancels): '));
        if ($backup === '' || ! is_file($backup) || ! is_readable($backup) || filesize($backup) <= 0) {
            echo "A readable nonempty backup file is required. No changes were made.\n";
            return 2;
        }
        if (! $this->yes('Have you independently verified that the backup can be restored? [y/N] ')
            || ! $this->yes('Are all writers stopped for the entire upgrade? [y/N] ')
            || $this->ask('Type the exact target database name to continue: ') !== $database
            || ! $this->yes('Run the upgrade on this database? [y/N] ')) {
            echo "Upgrade not confirmed; no changes were made.\n";
            return 2;
        }

        $lockName = 'finmanage-upgrade-'.substr(hash('sha256', $database), 0, 40);
        $locked = $this->db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName]);
        if ((int) ($locked->acquired ?? 0) !== 1) {
            echo "Another upgrade may be running; no changes were made.\n";
            return 2;
        }
        try {
            // An advisory lock coordinates this tool only; it does not stop other application writers.
            $rechecked = $inspect();
            if ($rechecked !== $initial || ! $this->ownsLock($lockName)) {
                echo "The database or migration files changed during confirmation. Inspect again.\n";
                return 2;
            }
            $preMigration = true;
            $guardedInspect = function () use ($inspect, $lockName, $initial, &$preMigration): array {
                if (! $this->ownsLock($lockName)) return ['state' => 'blocked', 'pending' => [], 'issues' => ['upgrade_lock_lost']];
                $report = $inspect();
                if ($preMigration && $report !== $initial) {
                    return ['state' => 'blocked', 'pending' => [], 'issues' => ['preflight_changed']];
                }
                return $report;
            };
            $coordinator = new UpgradeCoordinator(
                $guardedInspect,
                static fn (): bool => true, // Confirmation was obtained before acquiring the lock.
                function (array $report) use ($lockName, &$preMigration): int {
                    $preMigration = false;
                    return $this->runMigrations($report['pending'], $lockName);
                },
                fn (): bool => $this->reconcileVerified($lockName),
            );
            $result = $coordinator->run(false);
            if ($result['stage'] === 'complete') {
                echo "Migration and supported historical scope reconciliation completed.\n";
            } elseif ($result['stage'] === 'migration_unverified') {
                echo "Migration completion could not be verified. Inspect the ledger and schema before retrying.\n";
            } elseif ($result['stage'] === 'reconciliation_incomplete') {
                echo "Historical scope reconciliation is incomplete. Migrations already applied were not rolled back.\n";
            } elseif ($result['stage'] !== 'migration_failed') {
                echo "Upgrade state or lock changed. Inspect the database before retrying.\n";
            }
            return $result['exit'];
        } finally {
            $this->db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        }
    }

    /** @param list<string> $pending */
    private function runMigrations(array $pending, string $lockName): int
    {
        $environmentHash = $this->environmentHash();
        if ($environmentHash === null) {
            echo "The application environment cannot be verified. No migration was started.\n";
            return 2;
        }
        echo "Running the pending Laravel migrations.\n";
        $process = new Process([PHP_BINARY, $this->root.'/artisan', 'migrate', '--force', '--no-interaction'], $this->root);
        $process->setTimeout(null);
        if (! hash_equals($environmentHash, (string) $this->environmentHash()) || ! $this->ownsLock($lockName)) {
            echo "The connection configuration changed. No migration was started.\n";
            return 2;
        }
        $process->run();
        if (! $process->isSuccessful()) {
            $last = $this->lastReportedMigration($process->getOutput()."\n".$process->getErrorOutput(), $pending);
            echo "Migration failed (exit ".$process->getExitCode()."). Last reported migration: ".($last ?? 'unknown').".\n";
            echo "DDL may have committed; inspect the actual ledger and schema before retrying.\n";
            return 1;
        }
        return 0;
    }

    private function reconcileVerified(string $lockName): bool
    {
        if (! $this->ownsLock($lockName)) return false;
        $schemaIssues = (new PostMigrationVerifier($this->db))->issues();
        if ($schemaIssues !== []) {
            echo "Reconciliation schema is incomplete: ".implode(', ', $schemaIssues)."\n";
            return false;
        }
        return $this->reconcile($lockName);
    }

    private function reconcile(string $lockName): bool
    {
        $timezone = new BusinessTimezone();
        $permission = app(ScopedPermissionReadLock::class);
        $currency = new HistoricalCurrencyReconciler($this->db, app(ScopeCurrencyBackfill::class),
            static fn (User $actor): bool => $permission->allowsInSystem($actor, 'settings.application.update'));
        $timeWriter = new LegacyTimezoneReconciler($this->db,
            static fn (User $actor): bool => $permission->allowsInSystem($actor, 'settings.application.update'));
        $scopes = FinanceScope::withTrashed()->orderBy('id')->get();
        $work = [];
        foreach ($scopes as $scope) {
            $id = (int) $scope->id;
            echo "Inspecting scope #{$id} (".$scope->type->value.").\n";
            $preview = $currency->inspect($scope);
            if (($preview['exceptions'] ?? []) !== []) {
                echo 'Currency requires review: '.implode(', ', $preview['exceptions'])."\n";
                if (in_array('unlinked_goal_currency_unknown', $preview['exceptions'], true)) {
                    $file = $this->inputPath($this->ask('Goal evidence JSON file (blank cancels): '));
                    if ($file === '' || ! is_file($file) || ! is_readable($file) || filesize($file) > 5_000_000) return false;
                    $evidence = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
                    if (! is_array($evidence) || ! array_is_list($evidence)) return false;
                    $preview = $currency->inspect($scope, $evidence);
                }
            }
            if (($preview['exceptions'] ?? []) !== [] || ! is_string($preview['currency'] ?? null)
                || ($scope->currency_code !== null && $scope->currency_code !== $preview['currency'])) {
                echo "Currency could not be verified; no value will be guessed or overwritten.\n";
                return false;
            }
            $zone = null;
            $source = null;
            if (! $timezone->hasVerifiedLegacySource($scope)) {
                if ($scope->business_timezone !== null && $scope->business_timezone !== '') {
                    echo "Existing timezone has no matching verified provenance; manual review is required.\n";
                    return false;
                }
                if (($scope->metadata['timezone_provenance'] ?? null) !== null) {
                    echo "Existing timezone provenance requires manual review.\n";
                    return false;
                }
                $zone = $this->ask('Confirmed IANA timezone for this scope (blank cancels): ');
                if (! $timezone->valid($zone)) return false;
                $source = $this->ask('Source of the owner confirmation (blank cancels): ');
                if (trim($source) === '' || mb_strlen($source) > 500) return false;
            }
            if (($scope->currency_code === null || $zone !== null)
                && ($scope->status !== 'active' || $scope->deleted_at !== null || $scope->active_change_id !== null)) {
                echo "An inactive, archived or changing scope requires manual review.\n";
                return false;
            }
            $work[] = compact('scope', 'preview', 'zone', 'source');
        }
        $needsWrite = array_filter($work, static fn (array $item): bool => $item['scope']->currency_code === null || $item['zone'] !== null);
        if ($needsWrite === []) {
            if (! $this->ownsLock($lockName)) return false;
            echo 'Checked '.count($work)." scopes; no historical updates required.\n";
            return true;
        }
        $actorId = filter_var($this->ask('Active system administrator user ID: '), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $actor = $actorId ? User::query()->where('status', 'active')->whereNull('deleted_at')->find($actorId) : null;
        if (! $actor || ! $actor->can('settings.application.update')) {
            echo "The confirming user is inactive or lacks system settings permission.\n";
            return false;
        }
        foreach ($needsWrite as $item) {
            $scope = $item['scope'];
            echo 'Scope #'.$scope->id.': currency '.($scope->currency_code ?? $item['preview']['currency'])
                .($scope->currency_code === null ? ' (will be recorded)' : ' (already recorded)')
                .'; timezone '.($item['zone'] ?? $scope->business_timezone).($item['zone'] !== null ? ' (will be recorded)' : ' (already verified)')."\n";
        }
        if (! $this->yes('Confirm the listed currency and timezone sources for these scopes? [y/N] ')) return false;
        foreach ($needsWrite as $item) {
            $scope = $item['scope'];
            if (! $this->ownsLock($lockName)) return false;
            if ($scope->currency_code === null) {
                $currency->apply($scope, $actor, $item['preview'], $item['preview']['currency'], 'upgrade:'.Str::uuid());
                echo 'Scope #'.$scope->id." currency recorded with audit.\n";
            }
            if ($item['zone'] !== null) {
                if (! $this->ownsLock($lockName)) return false;
                $timeWriter->apply((int) $scope->id, $actor, $item['zone'], $item['source'], $timeWriter->inspect((int) $scope->id));
                echo 'Scope #'.$scope->id." timezone provenance recorded.\n";
            }
        }
        foreach ($work as $item) {
            $current = FinanceScope::withTrashed()->findOrFail($item['scope']->id);
            $fresh = $currency->inspect($current, $item['preview']['goal_evidence']);
            if (($fresh['exceptions'] ?? []) !== [] || ($fresh['currency'] ?? null) !== $current->currency_code
                || ! $timezone->hasVerifiedLegacySource($current)
                || ($item['zone'] !== null && $current->business_timezone !== $item['zone'])) {
                echo 'Scope #'.$current->id." could not be verified after reconciliation.\n";
                return false;
            }
        }
        return $this->ownsLock($lockName);
    }

    private function ownsLock(string $name): bool
    {
        $row = $this->db->selectOne('SELECT IS_USED_LOCK(?) AS holder, CONNECTION_ID() AS current_connection', [$name]);
        return $row && $row->holder !== null && (int) $row->holder === (int) $row->current_connection;
    }

    /** @param list<string> $pending */
    private function lastReportedMigration(string $output, array $pending): ?string
    {
        $last = null;
        $lastPosition = -1;
        foreach ($pending as $name) {
            $position = strrpos($output, $name);
            if ($position !== false && $position > $lastPosition) {
                $last = $name;
                $lastPosition = $position;
            }
        }
        return $last;
    }

    private function environmentHash(): ?string
    {
        if (app()->configurationIsCached() || is_file(app()->getCachedConfigPath())
            || is_file($this->root.'/bootstrap/cache/config.php')) return null;
        $files = [app()->environmentFilePath(), $this->root.'/config/database.php', $this->root.'/bootstrap/app.php', $this->root.'/VERSION'];
        $hashes = [];
        foreach ($files as $file) {
            if (! is_file($file) || ! is_readable($file) || ($hash = hash_file('sha256', $file)) === false) return null;
            $hashes[] = $hash;
        }
        return hash('sha256', implode(':', $hashes));
    }

    private function ask(string $question): string
    {
        echo $question;
        fflush(STDOUT);
        $answer = fgets(STDIN);
        return $answer === false ? '' : trim($answer);
    }

    private function yes(string $question): bool
    {
        return strtolower($this->ask($question)) === 'y';
    }

    private function inputPath(string $path): string
    {
        $path = trim($path);
        if (strlen($path) >= 2 && in_array($path[0], ["'", '"'], true) && $path[0] === $path[strlen($path) - 1]) {
            return substr($path, 1, -1);
        }
        return $path;
    }
}
