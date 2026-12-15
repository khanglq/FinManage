<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SpatieMigrationCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_spatie_permission_tables_exist(): void
    {
        $this->assertTrue(Schema::hasTable('roles'));
        $this->assertTrue(Schema::hasTable('permissions'));
        $this->assertTrue(Schema::hasTable('model_has_roles'));
        $this->assertTrue(Schema::hasTable('model_has_permissions'));
        $this->assertTrue(Schema::hasTable('role_has_permissions'));
        $this->assertTrue(Schema::hasColumn('roles', 'guard_name'));
        $this->assertTrue(Schema::hasColumn('permissions', 'guard_name'));
    }

    public function test_rbac_and_category_scope_rollout_uses_one_consolidated_migration(): void
    {
        $rolloutMigrations = glob(database_path('migrations/2026_07_03_00000*.php')) ?: [];

        $this->assertCount(1, $rolloutMigrations);
        $this->assertStringEndsWith(
            '2026_07_03_000000_install_rbac_and_category_scope.php',
            str_replace('\\', '/', $rolloutMigrations[0]),
        );
        $this->assertTrue(Schema::hasColumn('sub_categories', 'parent_id'));
        $this->assertTrue(Schema::hasColumn('sub_categories', 'depth'));
        $this->assertTrue(Schema::hasColumn('sub_categories', 'path'));
        $this->assertTrue(Schema::hasTable('role_category_permissions'));
    }
}
