<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Services\Upgrade\MigrationSafetyPolicy;
use PHPUnit\Framework\TestCase;

final class MigrationSafetyPolicyTest extends TestCase
{
    private function policy(): MigrationSafetyPolicy
    {
        $path = dirname(__DIR__, 3).'/app/Services/Upgrade/MigrationSafetyPolicy.php';
        self::assertFileExists($path);
        require_once $path;

        return new MigrationSafetyPolicy(['approved' => str_repeat('a', 64)]);
    }

    public function test_only_known_unmodified_pending_migrations_are_allowed(): void
    {
        $policy = $this->policy();
        self::assertSame([], $policy->issues(['approved'], ['approved' => str_repeat('a', 64)]));
        self::assertSame(['unreviewed_pending_migration'], $policy->issues(['unknown'], ['unknown' => str_repeat('b', 64)]));
        self::assertSame(['pending_migration_content_changed'], $policy->issues(['approved'], ['approved' => str_repeat('b', 64)]));
        self::assertSame(['pending_migration_content_changed'], $policy->issues(['approved'], []));
    }

    public function test_release_policy_matches_the_new_migration_files(): void
    {
        $this->policy();
        $files = glob(dirname(__DIR__, 3).'/database/migrations/2026_12_2*.php');
        self::assertNotFalse($files);
        $hashes = [];
        foreach ($files as $path) {
            $hashes[basename($path, '.php')] = hash_file('sha256', $path);
        }
        self::assertCount(17, $hashes);
        self::assertSame([], MigrationSafetyPolicy::forV014()->issues(array_keys($hashes), $hashes));
    }
}
