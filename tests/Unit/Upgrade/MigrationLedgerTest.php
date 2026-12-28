<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Services\Upgrade\MigrationLedger;
use PHPUnit\Framework\TestCase;

final class MigrationLedgerTest extends TestCase
{
    private function ledger(): MigrationLedger
    {
        $path = dirname(__DIR__, 3).'/app/Services/Upgrade/MigrationLedger.php';
        self::assertFileExists($path, 'The OSS upgrade ledger must exist.');
        require_once $path;

        return new MigrationLedger();
    }

    public function test_pending_migrations_are_computed_from_ledger_not_a_fixed_count(): void
    {
        $result = $this->ledger()->inspect(['001_first', '002_second', '003_third'], ['001_first'], true);

        self::assertSame('upgrade', $result['state']);
        self::assertSame(['002_second', '003_third'], $result['pending']);
        self::assertSame([], $result['issues']);
    }

    public function test_already_applied_migrations_are_not_pending(): void
    {
        $result = $this->ledger()->inspect(['001_first', '002_second'], ['001_first', '002_second'], true);

        self::assertSame('current', $result['state']);
        self::assertSame([], $result['pending']);
    }

    public function test_unknown_duplicate_or_out_of_order_history_blocks_upgrade(): void
    {
        $ledger = $this->ledger();
        self::assertSame('blocked', $ledger->inspect(['001_first'], ['001_unknown'], true)['state']);
        self::assertSame('blocked', $ledger->inspect(['001_first'], ['001_first', '001_first'], true)['state']);
        self::assertSame('blocked', $ledger->inspect(['001_first', '002_second'], ['002_second'], true)['state']);
    }

    public function test_database_without_ledger_is_fresh_only_when_no_user_tables_exist(): void
    {
        $ledger = $this->ledger();
        self::assertSame('fresh', $ledger->inspect(['001_first'], [], false)['state']);
        self::assertSame('blocked', $ledger->inspect(['001_first'], [], true)['state']);
    }

    public function test_application_migration_files_must_be_unique_and_nonempty(): void
    {
        $ledger = $this->ledger();
        self::assertSame('blocked', $ledger->inspect([], [], false)['state']);
        self::assertSame('blocked', $ledger->inspect(['001_first', '001_first'], [], false)['state']);
    }
}
