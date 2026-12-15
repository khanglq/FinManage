<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_schema_exists(): void
    {
        foreach (['roles', 'role_user', 'accounts', 'categories', 'sub_categories', 'transactions', 'budgets', 'goals', 'settings'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table {$table}");
        }

        $this->assertTrue(Schema::hasColumn('transactions', 'amount'));
        $this->assertTrue(Schema::hasColumn('accounts', 'deleted_at'));
        $this->assertTrue(Schema::hasColumn('transactions', 'project_id'));
    }
}
