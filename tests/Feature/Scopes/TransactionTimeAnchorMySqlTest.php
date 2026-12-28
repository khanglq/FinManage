<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransactionTimeAnchorMySqlTest extends TestCase
{
    public function test_mysql_stores_anchor_microseconds_and_keeps_them_on_unrelated_edit(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);

        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'UTC precision wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'UTC category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'UTC leaf']);
        $transaction = Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'name' => 'UTC precision',
            'type' => 'expense', 'status' => 'settled', 'amount' => '100', 'transaction_date' => '2026-12-17']);
        $anchor = DB::table('scope_time_anchors')->where('entity_type', 'transaction')
            ->where('entity_id', $transaction->id)->where('field_key', 'transaction_date');
        $this->assertSame('2026-12-16 17:00:00.000000', (clone $anchor)->value('instant_utc'));
        (clone $anchor)->update(['instant_utc' => '2026-12-16 17:30:00.123456', 'source_kind' => 'exact']);
        $transaction->update(['name' => 'UTC precision unchanged']);
        $this->assertSame('2026-12-16 17:30:00.123456', (clone $anchor)->value('instant_utc'));
        $this->assertSame(6, (int) DB::selectOne("select datetime_precision as precision_value from information_schema.columns where table_schema = database() and table_name = 'scope_time_anchors' and column_name = 'instant_utc'")->precision_value);

        $scope->update(['business_timezone' => 'America/Havana']);
        $fold = Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'name' => 'Automatic MySQL fold',
            'type' => 'expense', 'status' => 'settled', 'amount' => '100', 'transaction_date' => '2020-11-01']);
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $fold->id,
            'field_key' => 'transaction_date', 'source_kind' => 'auto_local', 'instant_utc' => '2020-11-01 04:00:00.000000']);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);

        $goal = \App\Models\Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'MySQL date goal', 'target_amount' => '100', 'target_date' => '2026-12-17']);
        $goalAnchor = DB::table('scope_time_anchors')->where('entity_type', 'goal')->where('entity_id', $goal->id)->where('field_key', 'target_date');
        $this->assertSame('2026-12-16 17:00:00.000000', (clone $goalAnchor)->value('instant_utc'));
        $goal->update(['target_date' => null]);
        $this->assertFalse((clone $goalAnchor)->exists());
        $goal->update(['target_date' => '2026-12-18']);
        $this->assertSame('2026-12-17 17:00:00.000000', (clone $goalAnchor)->value('instant_utc'));
        $this->assertSame(2, (int) (clone $goalAnchor)->value('source_revision'));
        $this->assertDatabaseHas('scope_time_anchor_history', ['entity_type' => 'goal', 'entity_id' => $goal->id,
            'field_key' => 'target_date', 'change_kind' => 'cleared']);
    }
}
