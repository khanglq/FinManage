<?php

namespace Tests\Feature\Personal;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PersonalTransactionLockMySqlTest extends TestCase
{
    public function test_personal_update_holds_scope_while_locking_transaction(): void
    {
        if (DB::getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Test wallet', 'opening_balance' => '0']);
        $category = Category::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Test category', 'type' => 'expense']);
        $leaf = SubCategory::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'category_id' => $category->id, 'name' => 'Test leaf']);
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Before', 'amount' => '100', 'transaction_date' => '2026-11-29']);
        config(['database.connections.mysql_personal_lock_second' => $config]);
        $second = DB::connection('mysql_personal_lock_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $attempted = false;
        $blocked = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted, &$blocked, $second, $scope): void {
            $sql = strtolower(str_replace('`', '', $query->sql));
            if ($attempted || ! str_contains($sql, 'from transactions') || ! str_contains($sql, 'for update')) return;
            $attempted = true;
            try {
                $second->table('finance_scopes')->where('id', $scope->id)->update(['name' => 'Concurrent change']);
            } catch (\Illuminate\Database\QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
        });
        $this->actingAs($user)->put('/personal/finance/transactions/'.$transaction->id, [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'After', 'amount' => '100', 'transaction_date' => '2026-11-29',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $this->assertSame('After', $transaction->fresh()->name);
        $this->assertNotSame('Concurrent change', $scope->fresh()->name);
    }
}
