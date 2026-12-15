<?php

namespace Tests\Feature\Scopes;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FinanceScopeMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_scope_schema_exists(): void
    {
        $this->assertTrue(Schema::hasTable('finance_scopes'));

        foreach ([
            'type',
            'parent_scope_id',
            'owner_user_id',
            'created_by_user_id',
            'name',
            'code',
            'status',
            'metadata',
            'deleted_at',
        ] as $column) {
            $this->assertTrue(Schema::hasColumn('finance_scopes', $column), $column);
        }
    }

    public function test_projects_have_finance_scope_bridge(): void
    {
        $this->assertTrue(Schema::hasColumn('projects', 'finance_scope_id'));
    }

    public function test_spatie_tables_have_finance_scope_context(): void
    {
        $this->assertTrue(Schema::hasColumn('roles', 'finance_scope_id'));
        $this->assertTrue(Schema::hasColumn('model_has_roles', 'finance_scope_id'));
        $this->assertTrue(Schema::hasColumn('model_has_permissions', 'finance_scope_id'));
    }

    public function test_fixture_creates_project_with_explicit_finance_scope(): void
    {
        $creator = User::factory()->create();

        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $creator->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ])->refresh();

        $this->assertNotNull($project->finance_scope_id);
        $this->assertDatabaseHas('finance_scopes', [
            'id' => $project->finance_scope_id,
            'type' => 'project',
            'owner_user_id' => $creator->id,
            'created_by_user_id' => $creator->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
            'status' => 'active',
        ]);
    }
}
