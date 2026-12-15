<?php

namespace Tests\Feature\Organizations;

use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationRoleHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_open_and_create_scoped_role(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'http-role-org']);
        $path = '/organizations/'.$scope->code.'/roles';
        $this->actingAs($owner)->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Organizations/Roles')->where('organization.code', $scope->code));
        $this->post($path, ['name' => 'viewer', 'display_name' => 'Viewer', 'permissions' => ['accounts.view'], 'category_scope' => []])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('roles', ['finance_scope_id' => $scope->id, 'name' => 'viewer']);
    }

    public function test_owner_cannot_edit_role_from_another_organization(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $service = app(OrganizationScopeService::class);
        $scope = $service->create($owner, ['name' => 'Org', 'code' => 'http-role-a']);
        $otherScope = $service->create($other, ['name' => 'Other', 'code' => 'http-role-b']);
        $role = Role::create(['finance_scope_id' => $otherScope->id, 'name' => 'foreign', 'guard_name' => 'web']);
        $this->actingAs($owner)->patchJson('/organizations/'.$scope->code.'/roles/'.$role->id,
            ['name' => 'foreign', 'display_name' => 'Wrong', 'permissions' => [], 'category_scope' => []])->assertNotFound();
    }
}
