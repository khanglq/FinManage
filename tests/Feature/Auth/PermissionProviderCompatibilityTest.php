<?php

namespace Tests\Feature\Auth;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PermissionScopeContext;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

use function getPermissionsTeamId;

class PermissionProviderCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_nested_scope_callback_restores_previous_scope(): void
    {
        $this->seed(PermissionSeeder::class);

        $owner = User::factory()->create(['status' => 'active']);
        $outer = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Outer Team']);
        $inner = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Inner Team']);
        $context = app(PermissionScopeContext::class);

        $context->runForScope($outer, function () use ($context, $outer, $inner): void {
            $this->assertSame($outer->id, getPermissionsTeamId());

            $context->runForScope($inner, function () use ($inner): void {
                $this->assertSame($inner->id, getPermissionsTeamId());
            });

            $this->assertSame($outer->id, getPermissionsTeamId());
        });

        $this->assertSame(0, getPermissionsTeamId());
    }

    public function test_provider_returns_scoped_assignment_ids_without_duplicates(): void
    {
        $this->seed(PermissionSeeder::class);

        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Provider Team']);
        $user = User::factory()->create(['status' => 'active']);
        $role = Role::query()->create([
            'finance_scope_id' => $scope->id,
            'project_id' => null,
            'name' => 'provider-test-role',
            'guard_name' => 'web',
        ]);

        $user->roles()->attach($role->id, [
            'finance_scope_id' => $scope->id,
            'project_id' => 0,
        ]);

        $provider = app(PermissionProvider::class);

        $this->assertSame([$scope->id], $provider->scopeIdsForUser($user));
        $this->assertSame([$owner->id, $user->id], $provider->userIdsForScope($scope));
        $this->assertSame([$role->id], $provider->roleIdsForUserInScope($user, $scope));
    }

    public function test_provider_returns_system_assignment_ids_without_duplicates(): void
    {
        $this->seed(PermissionSeeder::class);

        $user = User::factory()->create(['status' => 'active']);
        $role = Role::query()->create([
            'finance_scope_id' => 0,
            'project_id' => null,
            'name' => 'provider-system-role',
            'guard_name' => 'web',
        ]);

        $user->roles()->attach($role->id, [
            'finance_scope_id' => 0,
            'project_id' => 0,
        ]);

        $provider = app(PermissionProvider::class);

        $this->assertSame([$user->id], $provider->userIdsForSystem());
        $this->assertSame([$role->id], $provider->roleIdsForUserInSystem($user));
    }
}
