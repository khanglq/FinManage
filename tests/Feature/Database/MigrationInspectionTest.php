<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MigrationInspectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_migration_inspection_is_unregistered_without_writing(): void
    {
        $this->assertArrayNotHasKey('finmanage:migration-inspect', \Illuminate\Support\Facades\Artisan::all());
        $this->assertSame(0, DB::table('migration_runs')->count());
        $this->assertSame(0, DB::table('migration_items')->count());
        $this->assertSame(0, DB::table('migration_exceptions')->count());
    }
}
