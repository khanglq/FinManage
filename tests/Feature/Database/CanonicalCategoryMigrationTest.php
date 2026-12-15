<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CanonicalCategoryMigrationTest extends TestCase
{
    public function test_sqlite_rebuild_preserves_rows_references_and_sequence(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('sub_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('finance_scope_id');
        });
        foreach (['transactions', 'budgets'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name): void {
                $table->id();
                $table->unsignedBigInteger('finance_scope_id');
                $table->foreignId('sub_category_id')->constrained('sub_categories');
                $table->foreignId('global_sub_category_id')->nullable()->constrained('sub_categories');
                $table->foreignId('project_sub_category_id')->nullable()->constrained('sub_categories');
                if ($name === 'transactions') {
                    $table->date('transaction_date');
                    $table->index(['global_sub_category_id', 'transaction_date'], 'transactions_global_sub_category_date_index');
                    $table->index(['project_sub_category_id', 'transaction_date'], 'transactions_project_sub_category_date_index');
                }
            });
        }
        Schema::create('receipt_objects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->string('path');
        });
        DB::table('sub_categories')->insert(['id' => 1, 'finance_scope_id' => 3]);
        DB::table('transactions')->insert(['id' => 5, 'finance_scope_id' => 3, 'sub_category_id' => 1, 'global_sub_category_id' => 1, 'transaction_date' => '2026-12-06']);
        DB::table('budgets')->insert(['id' => 7, 'finance_scope_id' => 3, 'sub_category_id' => 1, 'project_sub_category_id' => 1]);
        DB::table('receipt_objects')->insert(['transaction_id' => 5, 'path' => 'receipt-kept']);
        DB::table('sqlite_sequence')->where('name', 'transactions')->update(['seq' => 100]);
        DB::table('sqlite_sequence')->where('name', 'budgets')->update(['seq' => 200]);
        $migration = require database_path('migrations/2026_12_06_000101_remove_obsolete_finance_category_columns.php');
        $migration->up();

        $this->assertDatabaseHas('transactions', ['id' => 5, 'finance_scope_id' => 3, 'sub_category_id' => 1]);
        $this->assertDatabaseHas('budgets', ['id' => 7, 'finance_scope_id' => 3, 'sub_category_id' => 1]);
        $this->assertDatabaseHas('receipt_objects', ['transaction_id' => 5, 'path' => 'receipt-kept']);
        $this->assertSame(100, (int) DB::table('sqlite_sequence')->where('name', 'transactions')->value('seq'));
        $this->assertSame(200, (int) DB::table('sqlite_sequence')->where('name', 'budgets')->value('seq'));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
        foreach (['transactions', 'budgets'] as $name) {
            $this->assertFalse(Schema::hasColumn($name, 'global_sub_category_id'));
            $this->assertFalse(Schema::hasColumn($name, 'project_sub_category_id'));
        }
    }
}
