<?php

namespace Tests\Feature\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\User;
use App\Services\Auth\PermissionScopeContext;
use App\Services\Auth\PermissionTeamContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

use function getPermissionsTeamId;
use function setPermissionsTeamId;

class PermissionScopeContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_permission_config_uses_finance_scope_id(): void
    {
        $this->assertSame('finance_scope_id', config('permission.column_names.team_foreign_key'));
    }

    public function test_system_context_sets_spatie_team_id_zero_and_restores_previous_context(): void
    {
        setPermissionsTeamId(99);

        $result = app(PermissionScopeContext::class)->runSystem(function (): string {
            $this->assertSame(0, getPermissionsTeamId());

            return 'system-ok';
        });

        $this->assertSame('system-ok', $result);
        $this->assertSame(99, getPermissionsTeamId());
    }

    public function test_scope_context_sets_spatie_team_id_to_finance_scope_and_resets(): void
    {
        $scope = FinanceScope::create([
            'type' => FinanceScopeType::Project,
            'name' => 'Project Scope',
            'status' => 'active',
        ]);

        app(PermissionScopeContext::class)->runForScope($scope, function () use ($scope): void {
            $this->assertSame($scope->id, getPermissionsTeamId());
        });

        $this->assertSame(0, getPermissionsTeamId());
    }

    public function test_scope_context_resets_to_system_when_callback_throws(): void
    {
        $scope = FinanceScope::create([
            'type' => FinanceScopeType::Project,
            'name' => 'Project Scope',
            'status' => 'active',
        ]);

        try {
            app(PermissionScopeContext::class)->runForScope($scope, function (): void {
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertSame(0, getPermissionsTeamId());
    }

    public function test_project_context_uses_project_finance_scope_id(): void
    {
        FinanceScope::create([
            'type' => FinanceScopeType::Organization,
            'name' => 'Default Organization',
            'status' => 'active',
        ]);

        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => User::factory()->create()->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ])->refresh();

        $this->assertNotSame($project->id, $project->finance_scope_id);

        app(PermissionTeamContext::class)->runForProject($project, function () use ($project): void {
            $this->assertSame($project->finance_scope_id, getPermissionsTeamId());
        });

        $this->assertSame(0, getPermissionsTeamId());
    }

    public function test_finance_scope_middleware_sets_scope_context_and_resets(): void
    {
        $user = User::factory()->create();
        $scope = FinanceScope::create([
            'type' => FinanceScopeType::Team,
            'owner_user_id' => $user->id,
            'created_by_user_id' => $user->id,
            'name' => 'Team Scope',
            'status' => 'active',
        ]);

        Route::middleware(['web', 'finance-scope.context'])
            ->get('/__test/scopes/{financeScope}/team-context', function (FinanceScope $financeScope) {
                return response()->json([
                    'scope_id' => $financeScope->id,
                    'request_scope_id' => request()->attributes->get('financeScope')?->id,
                    'team_id' => getPermissionsTeamId(),
                ]);
            });

        $this->actingAs($user)
            ->getJson("/__test/scopes/{$scope->id}/team-context")
            ->assertOk()
            ->assertJson([
                'scope_id' => $scope->id,
                'request_scope_id' => $scope->id,
                'team_id' => $scope->id,
            ]);

        $this->assertSame(0, getPermissionsTeamId());
    }

    public function test_project_context_sets_project_and_finance_scope_request_attributes(): void
    {
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ])->refresh();

        Route::middleware(['web', 'project.context'])
            ->get('/__test/projects/{project}/scope-attributes', function (Project $project) {
                return response()->json([
                    'project_id' => $project->id,
                    'request_project_id' => request()->attributes->get('project')?->id,
                    'finance_scope_id' => $project->finance_scope_id,
                    'request_finance_scope_id' => request()->attributes->get('financeScope')?->id,
                    'team_id' => getPermissionsTeamId(),
                ]);
            });

        $this->actingAs($user)
            ->getJson("/__test/projects/{$project->code}/scope-attributes")
            ->assertOk()
            ->assertJson([
                'project_id' => $project->id,
                'request_project_id' => $project->id,
                'finance_scope_id' => $project->finance_scope_id,
                'request_finance_scope_id' => $project->finance_scope_id,
                'team_id' => $project->finance_scope_id,
            ]);
    }
}
