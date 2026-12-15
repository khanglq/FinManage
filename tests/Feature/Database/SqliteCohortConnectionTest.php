<?php

namespace Tests\Feature\Database;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SqliteCohortConnectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_sqlite_connection_does_not_register_legacy_cohort_writer(): void
    {
        config(['finmanage.migration.cohort_writer' => 'legacy']);
        $connection = DB::build(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->expectException(\Illuminate\Database\QueryException::class);
        $connection->select('SELECT finmanage_cohort_writer()');
    }

    public function test_legacy_cohort_writer_does_not_block_current_http_writes(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['finance_scope_id' => $scope->id, 'name' => 'Wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Leaf', 'depth' => 1, 'path' => '/test/']);
        $pdo = DB::connection()->getPdo();
        $pdo->exec('CREATE TABLE w01_cohort_state (id INTEGER PRIMARY KEY, writer TEXT NOT NULL)');
        $pdo->exec("INSERT INTO w01_cohort_state (id, writer) VALUES (1, 'legacy')");
        config(['finmanage.migration.cohort_writer' => 'candidate']);

        $this->actingAs($user)->post('/personal/finance/transactions', [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Candidate write', 'amount' => '125', 'transaction_date' => '2026-11-29',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('transactions')->count());

        config(['finmanage.migration.cohort_writer' => null]);
        $this->actingAs($user)->post('/personal/finance/transactions', [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Unconfigured write', 'amount' => '125', 'transaction_date' => '2026-11-29',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('transactions')->count());
    }

    public function test_legacy_cohort_commands_are_not_registered(): void
    {
        $commands = \Illuminate\Support\Facades\Artisan::all();
        $this->assertArrayNotHasKey('finmanage:cohort-install-sqlite', $commands);
        $this->assertArrayNotHasKey('finmanage:cohort-verify-sqlite', $commands);
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('w01_cohort_state'));
    }
}
