<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Scopes\ScopeCurrencyBackfill;
use App\Services\Upgrade\HistoricalCurrencyReconciler;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\DateFactory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Factory as ValidationFactory;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[RunTestsInSeparateProcesses]
final class HistoricalCurrencyReconcilerTest extends TestCase
{
    private Manager $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->database = new Manager();
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app = $this->database->getContainer();
        $app->instance('db', $this->database->getDatabaseManager());
        $app->instance('date', new DateFactory());
        $translator = new Translator(new ArrayLoader(), 'en');
        $app->instance('translator', $translator);
        $app->instance('validator', new ValidationFactory($translator, $app));
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstances();
        $this->database->bootEloquent();
        $db = $this->database->getConnection();
        foreach ([
            'CREATE TABLE users (id INTEGER PRIMARY KEY, status TEXT, deleted_at TEXT)',
            'CREATE TABLE finance_scopes (id INTEGER PRIMARY KEY, type TEXT, owner_user_id INTEGER, status TEXT, metadata TEXT, currency_code TEXT, settings_version INTEGER, data_revision INTEGER, active_change_id INTEGER, deleted_at TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE accounts (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, currency TEXT, opening_balance NUMERIC, deleted_at TEXT)',
            'CREATE TABLE transactions (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, account_id INTEGER, currency_snapshot TEXT, amount NUMERIC, status TEXT, deleted_at TEXT)',
            'CREATE TABLE budgets (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, currency_snapshot TEXT, amount NUMERIC, deleted_at TEXT)',
            'CREATE TABLE goals (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, name TEXT, account_id INTEGER, opening_amount NUMERIC, target_amount NUMERIC, deposit_amount NUMERIC, deleted_at TEXT)',
            'CREATE TABLE goal_progress_history (id INTEGER PRIMARY KEY, goal_id INTEGER, amount NUMERIC)',
            'CREATE TABLE team_settlement_batches (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, currency TEXT, status TEXT)',
            'CREATE TABLE team_transaction_splits (id INTEGER PRIMARY KEY, finance_scope_id INTEGER)',
            'CREATE TABLE team_member_settlements (id INTEGER PRIMARY KEY, finance_scope_id INTEGER)',
            'CREATE TABLE team_settlement_payments (id INTEGER PRIMARY KEY, finance_scope_id INTEGER)',
            'CREATE TABLE team_contributions (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, finance_operation_id INTEGER, contributor_user_id INTEGER, entry_mode TEXT, amount NUMERIC)',
            'CREATE TABLE finance_operation_transactions (id INTEGER PRIMARY KEY, finance_operation_id INTEGER, transaction_id INTEGER, role TEXT)',
            'CREATE TABLE settings (id INTEGER PRIMARY KEY, user_id INTEGER, "key" TEXT, value TEXT, version INTEGER)',
            'CREATE TABLE migration_runs (id INTEGER PRIMARY KEY, run_key TEXT, run_type TEXT, status TEXT, rule_version TEXT, scope_id INTEGER, started_by_user_id INTEGER, from_settings_version INTEGER, input_revision INTEGER, config_digest TEXT, options TEXT, result TEXT, published_at TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE migration_items (id INTEGER PRIMARY KEY, migration_run_id INTEGER, source_table TEXT, source_key TEXT, target_scope_key TEXT, rule_version TEXT, source_fingerprint TEXT, status TEXT, before_data TEXT, after_data TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE migration_exceptions (id INTEGER PRIMARY KEY, migration_run_id INTEGER, migration_item_id INTEGER, code TEXT, status TEXT, resolved_by_user_id INTEGER, resolved_at TEXT, created_at TEXT, updated_at TEXT)',
        ] as $sql) $db->statement($sql);
        $db->table('users')->insert(['id' => 1, 'status' => 'active']);
        $db->table('finance_scopes')->insert(['id' => 1, 'type' => 'organization', 'status' => 'active', 'metadata' => '{}', 'settings_version' => 1, 'data_revision' => 1]);
        $db->table('accounts')->insert(['id' => 1, 'finance_scope_id' => 1, 'currency' => 'VND', 'opening_balance' => 0]);
    }

    private function actor(): User
    {
        $actor = $this->getMockBuilder(User::class)->onlyMethods(['can'])->getMock();
        $actor->id = 1;
        $actor->expects(self::atMost(1))->method('can')->willReturn(true);
        return $actor;
    }

    private function reconciler(bool $authorized = true): HistoricalCurrencyReconciler
    {
        $path = dirname(__DIR__, 3).'/app/Services/Upgrade/HistoricalCurrencyReconciler.php';
        self::assertFileExists($path);
        require_once $path;
        return new HistoricalCurrencyReconciler($this->database->getConnection(), new ScopeCurrencyBackfill(), static fn () => $authorized);
    }

    public function test_backfill_records_audit_using_the_existing_financial_service(): void
    {
        $reconciler = $this->reconciler();
        $scope = FinanceScope::findOrFail(1);
        $preview = $reconciler->inspect($scope);
        self::assertSame('VND', $preview['currency']);
        self::assertSame('applied', $reconciler->apply($scope, $this->actor(), $preview, 'VND', 'test-run-1')['status']);
        $db = $this->database->getConnection();
        self::assertSame('VND', $db->table('finance_scopes')->where('id', 1)->value('currency_code'));
        self::assertSame(1, $db->table('migration_runs')->count());
        self::assertSame(1, $db->table('migration_items')->count());
    }

    public function test_missing_or_changed_permission_does_not_write(): void
    {
        $reconciler = $this->reconciler(false);
        $scope = FinanceScope::findOrFail(1);
        $preview = $reconciler->inspect($scope);
        try {
            $reconciler->apply($scope, $this->actor(), $preview, 'VND', 'test-run-2');
            self::fail('Revoked permission must block the update.');
        } catch (RuntimeException) {
            self::assertNull($this->database->getConnection()->table('finance_scopes')->where('id', 1)->value('currency_code'));
            self::assertSame(0, $this->database->getConnection()->table('migration_runs')->count());
        }
    }

    public function test_mixed_currency_never_writes_an_audit_or_currency(): void
    {
        $db = $this->database->getConnection();
        $db->table('accounts')->insert(['id' => 2, 'finance_scope_id' => 1, 'currency' => 'USD', 'opening_balance' => 0]);
        $reconciler = $this->reconciler();
        $scope = FinanceScope::findOrFail(1);
        $preview = $reconciler->inspect($scope);
        self::assertContains('mixed', $preview['exceptions']);
        try {
            $reconciler->apply($scope, $this->actor(), $preview, 'VND', 'test-run-3');
            self::fail('Mixed currency must be reviewed.');
        } catch (RuntimeException) {
            self::assertSame(0, $db->table('migration_runs')->count());
            self::assertNull($db->table('finance_scopes')->where('id', 1)->value('currency_code'));
        }
    }

    public function test_changed_financial_data_invalidates_the_preview_without_writing(): void
    {
        $db = $this->database->getConnection();
        $reconciler = $this->reconciler();
        $scope = FinanceScope::findOrFail(1);
        $preview = $reconciler->inspect($scope);
        $db->table('accounts')->where('id', 1)->update(['opening_balance' => 10]);
        try {
            $reconciler->apply($scope, $this->actor(), $preview, 'VND', 'test-run-4');
            self::fail('Changed evidence must invalidate the preview.');
        } catch (ValidationException) {
            self::assertSame(0, $db->table('migration_runs')->count());
            self::assertNull($db->table('finance_scopes')->where('id', 1)->value('currency_code'));
        }
    }

    public function test_invalid_goal_evidence_is_rejected_before_inspection(): void
    {
        $reconciler = $this->reconciler();
        $scope = FinanceScope::findOrFail(1);
        $this->expectException(RuntimeException::class);
        $reconciler->inspect($scope, [['source' => __FILE__, 'source_sha256' => str_repeat('0', 64)]]);
    }
}
