<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CanonicalCategorySchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_tables_expose_only_the_canonical_category_column(): void
    {
        foreach (['transactions', 'budgets'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'sub_category_id'));
            $this->assertFalse(Schema::hasColumn($table, 'global_sub_category_id'));
            $this->assertFalse(Schema::hasColumn($table, 'project_sub_category_id'));
        }
    }
}
