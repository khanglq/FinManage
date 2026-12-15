<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SharedFinanceMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_tables_use_nullable_creator_audit_columns(): void
    {
        foreach (['accounts', 'transactions', 'budgets', 'goals'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'created_by_user_id'));
            $this->assertFalse(Schema::hasColumn($table, 'user_id'));
        }
    }

    public function test_deleting_creator_keeps_shared_finance_records(): void
    {
        $creator = User::factory()->create();
        $accountId = DB::table('accounts')->insertGetId([
            'created_by_user_id' => $creator->id,
            'name' => 'Shared account',
            'opening_balance' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Expense',
            'type' => 'expense',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $subCategoryId = DB::table('sub_categories')->insertGetId([
            'category_id' => $categoryId,
            'name' => 'Office',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('transactions')->insert([
            'created_by_user_id' => $creator->id,
            'account_id' => $accountId,
            'sub_category_id' => $subCategoryId,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Shared transaction',
            'amount' => 100,
            'transaction_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('budgets')->insert([
            'created_by_user_id' => $creator->id,
            'sub_category_id' => $subCategoryId,
            'scope_key' => "project:0|global:{$subCategoryId}|project_category:0",
            'period_start' => now()->startOfMonth()->toDateString(),
            'amount' => 1000,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('goals')->insert([
            'created_by_user_id' => $creator->id,
            'account_id' => $accountId,
            'name' => 'Shared goal',
            'opening_amount' => 0,
            'target_amount' => 1000,
            'deposit_amount' => 0,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $creator->forceDelete();

        foreach (['accounts', 'transactions', 'budgets', 'goals'] as $table) {
            $this->assertDatabaseHas($table, ['created_by_user_id' => null]);
        }
    }

    public function test_budget_is_unique_per_scope_key_and_period_globally(): void
    {
        $firstCreator = User::factory()->create();
        $secondCreator = User::factory()->create();
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Expense',
            'type' => 'expense',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $subCategoryId = DB::table('sub_categories')->insertGetId([
            'category_id' => $categoryId,
            'name' => 'Office',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $period = now()->startOfMonth()->toDateString();

        DB::table('budgets')->insert([
            'created_by_user_id' => $firstCreator->id,
            'sub_category_id' => $subCategoryId,
            'scope_key' => "project:0|global:{$subCategoryId}|project_category:0",
            'period_start' => $period,
            'amount' => 1000,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('budgets')->insert([
            'created_by_user_id' => $secondCreator->id,
            'sub_category_id' => $subCategoryId,
            'scope_key' => "project:0|global:{$subCategoryId}|project_category:0",
            'period_start' => $period,
            'amount' => 2000,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
