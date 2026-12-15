<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Category;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\User;
use App\Services\Organizations\OrganizationRoleService;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class OrganizationRoleServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_organization_owner_has_scoped_management_permissions(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'owner-permissions-org']);
        $provider = app(PermissionProvider::class);
        foreach (['organizations.members.manage', 'organizations.invitations.manage', 'organizations.roles.manage'] as $permission) {
            $this->assertTrue($provider->canInScope($owner, $scope, $permission));
        }
    }

    public function test_owner_creates_a_scoped_role_with_permitted_categories(): void
    {
        [$owner, $scope] = $this->organization();
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Costs', 'type' => 'expense']);
        $ownerRole = Role::query()->where('finance_scope_id', $scope->id)->where('name', 'organization-owner')->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $ownerRole->id, 'category_id' => $category->id]);

        $role = app(OrganizationRoleService::class)->create($owner, $scope, [
            'name' => 'reviewer', 'display_name' => 'Reviewer', 'permissions' => ['accounts.view'],
            'category_scope' => [['type' => 'category', 'id' => $category->id]],
        ]);

        $this->assertSame((int) $scope->id, (int) $role->finance_scope_id);
        $this->assertTrue($role->hasPermissionTo('accounts.view'));
        $this->assertDatabaseHas('role_category_permissions', ['role_id' => $role->id, 'category_id' => $category->id]);
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $scope->id, 'actor_user_id' => $owner->id, 'role_id' => $role->id, 'action' => 'role.created']);
    }

    public function test_role_and_access_audit_roll_back_together(): void
    {
        [$owner, $scope] = $this->organization();
        try {
            DB::transaction(function () use ($owner, $scope): void {
                app(OrganizationRoleService::class)->create($owner, $scope, [
                    'name' => 'rolled-back', 'display_name' => 'Rolled back', 'permissions' => ['accounts.view'],
                ]);
                throw new \RuntimeException('Simulated failure');
            });
            $this->fail('The transaction should fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated failure', $exception->getMessage());
        }
        $this->assertDatabaseMissing('roles', ['finance_scope_id' => $scope->id, 'name' => 'rolled-back']);
        $this->assertDatabaseMissing('finance_scope_access_audits', ['finance_scope_id' => $scope->id, 'action' => 'role.created']);
    }

    public function test_owner_updates_and_deletes_an_unassigned_role_with_audit(): void
    {
        [$owner, $scope] = $this->organization();
        $service = app(OrganizationRoleService::class);
        $role = $service->create($owner, $scope, ['name' => 'temporary', 'display_name' => 'Temporary', 'permissions' => ['accounts.view']]);
        $service->update($owner, $scope, $role, ['name' => 'temporary', 'display_name' => 'Updated', 'permissions' => []]);
        $this->assertSame('Updated', $role->refresh()->display_name);
        $this->assertFalse($role->hasPermissionTo('accounts.view'));
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $scope->id, 'role_id' => $role->id, 'action' => 'role.updated']);
        $service->delete($owner, $scope, $role);
        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $scope->id, 'role_id' => $role->id, 'action' => 'role.deleted']);
    }

    public function test_owner_role_and_assigned_role_cannot_be_deleted(): void
    {
        [$owner, $scope] = $this->organization();
        $service = app(OrganizationRoleService::class);
        $ownerRole = Role::query()->where('finance_scope_id', $scope->id)->where('name', 'organization-owner')->firstOrFail();
        $assigned = $service->create($owner, $scope, ['name' => 'assigned', 'display_name' => 'Assigned', 'permissions' => ['accounts.view']]);
        $member = User::factory()->create(['status' => 'active']);
        app(PermissionProvider::class)->assignRole($member, $scope, $assigned->id);
        foreach ([$ownerRole, $assigned] as $role) {
            try {
                $service->delete($owner, $scope, $role);
                $this->fail('The owner or an assigned role must not be deleted.');
            } catch (ValidationException) {
                $this->assertDatabaseHas('roles', ['id' => $role->id]);
            }
        }
    }

    public function test_owner_cannot_create_role_with_foreign_category_or_permission_not_held(): void
    {
        [$owner, $scope] = $this->organization();
        $otherOwner = User::factory()->create(['status' => 'active']);
        $other = app(OrganizationScopeService::class)->create($otherOwner, ['name' => 'Other', 'code' => 'role-other']);
        $foreign = Category::create(['finance_scope_id' => $other->id, 'name' => 'Foreign', 'type' => 'expense']);
        $service = app(OrganizationRoleService::class);
        foreach ([
            ['name' => 'foreign', 'display_name' => 'Foreign', 'permissions' => ['accounts.view'], 'category_scope' => [['type' => 'category', 'id' => $foreign->id]]],
            ['name' => 'elevated', 'display_name' => 'Elevated', 'permissions' => ['settings.roles.manage'], 'category_scope' => []],
        ] as $data) {
            try {
                $service->create($owner, $scope, $data);
                $this->fail('Out-of-scope delegation must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
                $this->assertDatabaseMissing('roles', ['finance_scope_id' => $scope->id, 'name' => $data['name']]);
            }
        }
    }

    private function organization(): array
    {
        $this->seed(PermissionSeeder::class);
        Permission::query()->firstOrCreate(['name' => 'organizations.roles.manage', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'role-org']);
        Role::query()->where('finance_scope_id', $scope->id)->where('name', 'organization-owner')->firstOrFail()
            ->givePermissionTo('organizations.roles.manage');

        return [$owner, $scope];
    }
}
