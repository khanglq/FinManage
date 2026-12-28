<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Services\Upgrade\PostMigrationVerifier;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class PostMigrationVerifierTest extends TestCase
{
    public function test_incomplete_migrated_schema_is_blocked_using_only_reads(): void
    {
        $db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $db->statement('CREATE TABLE finance_scopes (id INTEGER PRIMARY KEY, type TEXT)');
        $db->statement('CREATE TABLE budgets (id INTEGER PRIMARY KEY, finance_scope_id INTEGER, category_bucket TEXT, period_month TEXT, period_slot INTEGER)');
        $db->enableQueryLog();
        require_once dirname(__DIR__, 3).'/app/Services/Upgrade/PostMigrationVerifier.php';
        $issues = (new PostMigrationVerifier($db))->issues();
        self::assertContains('missing_reconciliation_schema:finance_scopes', $issues);
        self::assertContains('missing_reconciliation_schema:migration_runs', $issues);
        self::assertContains('missing_reconciliation_schema:permissions', $issues);
        self::assertContains('missing_or_incompatible_index:budgets_scope_category_month_slot_unique', $issues);
        foreach ($db->getQueryLog() as $query) self::assertMatchesRegularExpression('/^\s*(select|pragma)\b/i', $query['query']);
    }
}
