<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\User;
use App\Services\Organizations\OrganizationMemberAccessGuard;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OrganizationMemberAccessGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_delegate_only_a_role_in_the_same_organization(): void
    {
        [$owner, $organization] = $this->organization();
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'reader', 'guard_name' => 'web']);
        $role->givePermissionTo('accounts.view');

        DB::transaction(function () use ($owner, $organization, $role): void {
            $guard = app(OrganizationMemberAccessGuard::class);
            $scope = $guard->lock($owner, $organization, 'organizations.members.manage');
            $guard->assertRoleDelegable($owner, $scope, $role);
        });

        $this->assertTrue(true);
    }

    public function test_cross_organization_and_owner_roles_cannot_be_delegated(): void
    {
        [$owner, $organization] = $this->organization();
        [, $other] = $this->organization('guard-other');
        $foreignRole = Role::create(['finance_scope_id' => $other->id, 'name' => 'foreign', 'guard_name' => 'web']);
        $ownerRole = Role::query()->where('finance_scope_id', $organization->id)->where('name', 'organization-owner')->firstOrFail();
        $guard = app(OrganizationMemberAccessGuard::class);

        foreach ([$foreignRole, $ownerRole] as $role) {
            try {
                DB::transaction(function () use ($guard, $owner, $organization, $role): void {
                    $scope = $guard->lock($owner, $organization, 'organizations.members.manage');
                    $guard->assertRoleDelegable($owner, $scope, $role);
                });
                $this->fail('A role outside the scope or the owner role must not be delegated.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('role_id', $exception->errors());
            }
        }
    }

    public function test_manager_cannot_delegate_permissions_or_categories_they_do_not_have(): void
    {
        [$owner, $organization] = $this->organization();
        $manager = User::factory()->create(['status' => 'active']);
        $managerRole = Role::create(['finance_scope_id' => $organization->id, 'name' => 'limited-manager', 'guard_name' => 'web']);
        $managerRole->givePermissionTo(['organizations.members.manage', 'accounts.view']);
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $manager->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($manager, $organization, $managerRole->id);
        $allowed = Category::create(['finance_scope_id' => $organization->id, 'name' => 'Allowed', 'type' => 'expense']);
        $hidden = Category::create(['finance_scope_id' => $organization->id, 'name' => 'Hidden', 'type' => 'expense']);
        RoleCategoryPermission::create(['role_id' => $managerRole->id, 'category_id' => $allowed->id]);
        $target = Role::create(['finance_scope_id' => $organization->id, 'name' => 'target', 'guard_name' => 'web']);
        $target->givePermissionTo('transactions.create');
        $guard = app(OrganizationMemberAccessGuard::class);

        try {
            DB::transaction(fn () => $guard->assertRoleDelegable($manager, $guard->lock($manager, $organization, 'organizations.members.manage'), $target));
            $this->fail('A manager must not delegate a permission they do not hold.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('role_id', $exception->errors());
        }

        $target->syncPermissions(['accounts.view']);
        RoleCategoryPermission::create(['role_id' => $target->id, 'category_id' => $hidden->id]);
        try {
            DB::transaction(fn () => $guard->assertRoleDelegable($manager, $guard->lock($manager, $organization, 'organizations.members.manage'), $target));
            $this->fail('A manager must not delegate a category outside their access.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('role_id', $exception->errors());
        }
    }

    public function test_nonmember_and_archived_organization_cannot_manage_members(): void
    {
        [$owner, $organization] = $this->organization();
        $stranger = User::factory()->create(['status' => 'active']);
        $guard = app(OrganizationMemberAccessGuard::class);
        try {
            DB::transaction(fn () => $guard->lock($stranger, $organization, 'organizations.members.manage'));
            $this->fail('A nonmember must not manage the organization.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $organization->update(['status' => 'archived']);
        $this->expectException(HttpException::class);
        DB::transaction(fn () => $guard->lock($owner, $organization, 'organizations.members.manage'));
    }

    private function organization(string $code = 'guard-org'): array
    {
        $this->seed(PermissionSeeder::class);
        Permission::query()->firstOrCreate(['name' => 'organizations.members.manage', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $owner = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => $code, 'code' => $code]);
        Role::query()->where('finance_scope_id', $organization->id)->where('name', 'organization-owner')->firstOrFail()
            ->givePermissionTo('organizations.members.manage');

        return [$owner, $organization];
    }
}
