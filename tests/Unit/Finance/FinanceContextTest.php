<?php

namespace Tests\Unit\Finance;

use App\Finance\FinanceContext;
use App\Models\FinanceScope;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class FinanceContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_context_has_no_project_id(): void
    {
        $context = FinanceContext::organization($this->defaultOrganization());

        $this->assertTrue($context->isGlobal());
        $this->assertFalse($context->isProject());
        $this->assertNull($context->projectId());
        $this->assertSame($this->defaultOrganization()->id, $context->financeScopeId());
    }

    public function test_project_context_accepts_project_model(): void
    {
        $project = $this->createProject('Project Model');

        $context = FinanceContext::project($project);

        $this->assertFalse($context->isGlobal());
        $this->assertTrue($context->isProject());
        $this->assertSame($project->id, $context->projectId());
        $this->assertSame($project->finance_scope_id, $context->financeScopeId());
    }

    public function test_project_context_accepts_project_id(): void
    {
        $project = $this->createProject('Project ID');
        $context = FinanceContext::project($project->id);

        $this->assertSame($project->id, $context->projectId());
        $this->assertSame($project->finance_scope_id, $context->financeScopeId());
    }

    public function test_organization_context_accepts_scope(): void
    {
        $scope = $this->defaultOrganization();

        $context = FinanceContext::organization($scope);

        $this->assertTrue($context->isGlobal());
        $this->assertFalse($context->isProject());
        $this->assertSame($scope->id, $context->financeScopeId());
    }

    public function test_project_context_rejects_non_positive_id(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FinanceContext::project(0);
    }

    private function defaultOrganization(): FinanceScope
    {
        return FinanceScope::query()
            ->where('type', 'organization')
            ->where('code', 'default-organization')
            ->sole();
    }

    private function createProject(string $name): Project
    {
        return \Tests\Support\ProjectFixture::create([
            'name' => $name,
            'code' => strtoupper(str_replace(' ', '-', $name)).'-'.uniqid(),
            'status' => 'active',
        ])->refresh();
    }
}
