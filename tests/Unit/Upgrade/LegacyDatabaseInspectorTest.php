<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Services\Upgrade\LegacyDatabaseInspector;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class LegacyDatabaseInspectorTest extends TestCase
{
    private SQLiteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE migrations (id INTEGER PRIMARY KEY, migration TEXT, batch INTEGER)');
        $this->connection->statement('CREATE TABLE finance_scopes (id INTEGER PRIMARY KEY, type TEXT, status TEXT, metadata TEXT, business_timezone TEXT)');
        $this->connection->statement('CREATE TABLE budgets (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, sub_category_id INTEGER, period_start TEXT)');
        $this->connection->statement('CREATE TABLE settings (id INTEGER PRIMARY KEY, user_id INTEGER, "key" TEXT)');
        $this->connection->statement('CREATE TABLE accounts (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, currency TEXT)');
        $this->connection->statement('CREATE TABLE transactions (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, account_id INTEGER, currency_snapshot TEXT)');
        $this->connection->table('migrations')->insert(['id' => 1, 'migration' => '001_first', 'batch' => 1]);
    }

    private function inspector(): LegacyDatabaseInspector
    {
        $root = dirname(__DIR__, 3);
        $path = $root.'/app/Services/Upgrade/LegacyDatabaseInspector.php';
        self::assertFileExists($path, 'The OSS legacy inspector must exist.');
        require_once $root.'/app/Services/Upgrade/MigrationLedger.php';
        require_once $path;

        return new LegacyDatabaseInspector($this->connection);
    }

    public function test_valid_legacy_schema_is_inspected_without_writes(): void
    {
        $this->connection->enableQueryLog();
        $report = $this->inspector()->inspect(['001_first', '002_second']);

        self::assertSame('upgrade', $report['state']);
        self::assertSame(['002_second'], $report['pending']);
        self::assertSame([], $report['issues']);
        foreach ($this->connection->getQueryLog() as $query) {
            self::assertMatchesRegularExpression('/^\s*(select|pragma)\b/i', $query['query']);
        }
    }

    public function test_missing_scope_duplicate_budget_and_global_settings_are_blocked(): void
    {
        $this->connection->table('budgets')->insert([
            ['id' => 1, 'finance_scope_id' => null, 'sub_category_id' => 1, 'period_start' => '2026-12-01'],
            ['id' => 2, 'finance_scope_id' => 1, 'sub_category_id' => 1, 'period_start' => '2026-12-01'],
            ['id' => 3, 'finance_scope_id' => 1, 'sub_category_id' => 1, 'period_start' => '2026-12-20'],
        ]);
        $this->connection->table('settings')->insert([
            ['id' => 1, 'user_id' => null, 'key' => 'application'],
            ['id' => 2, 'user_id' => null, 'key' => 'application'],
        ]);

        $report = $this->inspector()->inspect(['001_first', '002_second']);

        self::assertSame('blocked', $report['state']);
        self::assertContains('budget_scope_missing', $report['issues']);
        self::assertContains('duplicate_budget_period', $report['issues']);
        self::assertContains('duplicate_global_setting', $report['issues']);
    }

    public function test_transaction_account_currency_and_scope_mismatches_are_blocked(): void
    {
        $this->connection->table('accounts')->insert(['id' => 1, 'finance_scope_id' => 1, 'currency' => 'VND']);
        $this->connection->table('transactions')->insert([
            ['id' => 1, 'finance_scope_id' => 2, 'account_id' => 1, 'currency_snapshot' => 'VND'],
            ['id' => 2, 'finance_scope_id' => 1, 'account_id' => 99, 'currency_snapshot' => 'USD'],
        ]);

        $report = $this->inspector()->inspect(['001_first', '002_second']);

        self::assertSame('blocked', $report['state']);
        self::assertContains('transaction_account_mismatch', $report['issues']);
        self::assertContains('orphan_transaction_account', $report['issues']);
    }

    public function test_invalid_scope_metadata_blocks_upgrade_without_guessing_a_timezone(): void
    {
        $this->connection->table('finance_scopes')->insert(['id' => 1, 'type' => 'personal', 'status' => 'active', 'metadata' => '{bad', 'business_timezone' => null]);

        $report = $this->inspector()->inspect(['001_first', '002_second']);

        self::assertSame('blocked', $report['state']);
        self::assertContains('scope_metadata_invalid', $report['issues']);
    }

    public function test_pending_migration_with_an_existing_target_table_is_blocked(): void
    {
        $this->connection->statement('CREATE TABLE scope_time_anchors (id INTEGER PRIMARY KEY, scope_id INTEGER)');
        $report = $this->inspector()->inspect(['001_first', '2026_12_23_000001_create_scope_time_anchors']);

        self::assertSame('blocked', $report['state']);
        self::assertContains('pending_migration_target_exists:scope_time_anchors', $report['issues']);
    }

    public function test_incompatible_existing_budget_index_blocks_period_migration(): void
    {
        $this->connection->statement('CREATE INDEX budgets_scope_category_month_slot_unique ON budgets (finance_scope_id)');
        $report = $this->inspector()->inspect(['001_first', '2026_12_23_000004_add_period_key_v2']);

        self::assertSame('blocked', $report['state']);
        self::assertContains('incompatible_index:budgets_scope_category_month_slot_unique', $report['issues']);
    }

    public function test_incompatible_settlement_and_global_settings_indexes_block_migrations(): void
    {
        $this->connection->statement('CREATE TABLE team_settlement_batches (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, period_start TEXT, period_end TEXT)');
        $this->connection->statement('CREATE INDEX team_batches_scope_period_slot_unique ON team_settlement_batches (finance_scope_id)');
        $this->connection->statement('CREATE INDEX settings_global_key_unique ON settings ("key")');
        $report = $this->inspector()->inspect(['001_first', '2026_12_23_000004_add_period_key_v2', '2026_12_24_000001_add_global_settings_currency_catalog']);

        self::assertSame('blocked', $report['state']);
        self::assertContains('incompatible_index:team_batches_scope_period_slot_unique', $report['issues']);
        self::assertContains('incompatible_index:settings_global_key_unique', $report['issues']);
    }

    public function test_partially_created_period_columns_require_review_before_migration(): void
    {
        $this->connection->statement('CREATE TABLE team_settlement_batches (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, period_start TEXT, period_end TEXT, period_slot INTEGER)');
        $report = $this->inspector()->inspect(['001_first', '2026_12_23_000004_add_period_key_v2']);

        self::assertSame('blocked', $report['state']);
        self::assertContains('pending_migration_column_exists:team_settlement_batches.period_slot', $report['issues']);
    }

    public function test_partially_created_currency_columns_require_review_before_migration(): void
    {
        $this->connection->statement('ALTER TABLE finance_scopes ADD COLUMN currency_code TEXT');
        $this->connection->statement('ALTER TABLE settings ADD COLUMN global_key TEXT');
        $report = $this->inspector()->inspect([
            '001_first', '2026_12_24_000001_add_global_settings_currency_catalog', '2026_12_24_000002_add_scope_currency_code',
        ]);

        self::assertSame('blocked', $report['state']);
        self::assertContains('pending_migration_column_exists:finance_scopes.currency_code', $report['issues']);
        self::assertContains('pending_migration_column_exists:settings.global_key', $report['issues']);
    }
}
