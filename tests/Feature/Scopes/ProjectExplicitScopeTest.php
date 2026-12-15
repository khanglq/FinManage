<?php

namespace Tests\Feature\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Scopes\ProjectFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectExplicitScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_creation_requires_explicit_project_scope(): void
    {
        $owner = User::factory()->create();
        $this->expectException(\LogicException::class);
        Project::create(['name' => 'Missing scope', 'code' => 'MISSING-SCOPE', 'created_by_user_id' => $owner->id]);
    }

    public function test_organization_scope_cannot_be_used_as_project_scope(): void
    {
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $this->expectException(\LogicException::class);
        Project::create(['name' => 'Wrong scope', 'code' => 'WRONG-SCOPE', 'finance_scope_id' => $organization->id]);
    }

    public function test_valid_explicit_project_scope_is_kept(): void
    {
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $scope = FinanceScope::create(['type' => FinanceScopeType::Project, 'parent_scope_id' => $organization->id,
            'name' => 'Explicit scope', 'code' => 'EXPLICIT-SCOPE', 'status' => 'active']);
        $project = Project::create(['name' => 'Explicit scope', 'code' => 'EXPLICIT-SCOPE', 'finance_scope_id' => $scope->id]);
        $this->assertSame($scope->id, $project->finance_scope_id);
        $this->assertSame($organization->id, $project->financeScope->parent_scope_id);
    }

    public function test_project_scope_must_have_an_organization_parent(): void
    {
        $scope = FinanceScope::create(['type' => FinanceScopeType::Project, 'parent_scope_id' => null,
            'name' => 'Orphan', 'code' => 'ORPHAN-SCOPE', 'status' => 'active']);
        $this->expectException(\LogicException::class);
        Project::create(['name' => 'Orphan', 'code' => 'ORPHAN-PROJECT', 'finance_scope_id' => $scope->id]);
    }

    public function test_scope_service_does_not_create_a_default_scope_for_an_unscoped_project(): void
    {
        $project = new Project(['name' => 'Unscoped', 'code' => 'UNSCOPED']);
        $this->expectException(\LogicException::class);
        app(ProjectFinanceScopeService::class)->ensureFor($project);
    }
}
