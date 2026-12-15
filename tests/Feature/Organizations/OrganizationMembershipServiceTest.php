<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScopeMember;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\OrganizationMembershipService;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class OrganizationMembershipServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_changes_role_and_removes_member_with_audit(): void
    {
        [$owner, $scope, $member, $membership, $first, $second] = $this->fixture();
        $service = app(OrganizationMembershipService::class);
        $oldVersion = $service->version($scope, $membership);
        $service->changeRole($owner, $scope, $membership, $second, $oldVersion);
        $this->assertSame([$second->id], app(PermissionProvider::class)->roleIdsForUserInScope($member, $scope));
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $scope->id, 'target_user_id' => $member->id, 'action' => 'member.role_changed']);
        try {
            $service->remove($owner, $scope, $membership, $oldVersion);
            $this->fail('A stale form must not remove the member.');
        } catch (ValidationException) {
            $this->assertSame('active', $membership->refresh()->status);
        }
        $service->remove($owner, $scope, $membership, $service->version($scope, $membership));
        $this->assertSame('removed', $membership->refresh()->status);
        $this->assertSame([], app(PermissionProvider::class)->roleIdsForUserInScope($member, $scope));
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $scope->id, 'target_user_id' => $member->id, 'action' => 'member.removed']);
    }

    public function test_owner_cannot_be_removed_or_have_owner_role_replaced(): void
    {
        [$owner, $scope, , , , $role] = $this->fixture();
        $ownerMembership = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)->where('user_id', $owner->id)->firstOrFail();
        $service = app(OrganizationMembershipService::class);
        foreach (['remove', 'change'] as $operation) {
            try {
                $version = $service->version($scope, $ownerMembership);
                if ($operation === 'remove') {
                    $service->remove($owner, $scope, $ownerMembership, $version);
                } else {
                    $service->changeRole($owner, $scope, $ownerMembership, $role, $version);
                }
                $this->fail('Owner access must be protected.');
            } catch (ValidationException) {
                $this->assertSame('active', $ownerMembership->refresh()->status);
            }
        }
    }

    public function test_changed_role_invalidates_member_form_and_direct_permissions_cannot_exceed_actor(): void
    {
        [$owner, $scope, $member, $membership, $first, $second] = $this->fixture();
        $service = app(OrganizationMembershipService::class);
        $version = $service->version($scope, $membership);
        $first->givePermissionTo('transactions.view');
        try {
            $service->changeRole($owner, $scope, $membership, $second, $version);
            $this->fail('Changes to a role should invalidate an open member form.');
        } catch (ValidationException) {
            $this->assertSame([$first->id], app(PermissionProvider::class)->roleIdsForUserInScope($member, $scope));
        }
        $permission = Permission::query()->where('name', 'settings.roles.manage')->firstOrFail();
        DB::table('model_has_permissions')->insert([
            'permission_id' => $permission->id, 'model_type' => $member->getMorphClass(), 'model_id' => $member->id,
            'finance_scope_id' => $scope->id, 'project_id' => 0,
        ]);
        try {
            $service->remove($owner, $scope, $membership, $service->version($scope, $membership));
            $this->fail('A manager must not remove direct permissions they cannot delegate.');
        } catch (ValidationException) {
            $this->assertSame('active', $membership->refresh()->status);
        }
    }

    private function fixture(): array
    {
        $this->seed(PermissionSeeder::class);
        Permission::query()->firstOrCreate(['name' => 'organizations.members.manage', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'member-org']);
        Role::query()->where('finance_scope_id', $scope->id)->where('name', 'organization-owner')->firstOrFail()
            ->givePermissionTo('organizations.members.manage');
        $first = Role::create(['finance_scope_id' => $scope->id, 'name' => 'first', 'guard_name' => 'web']);
        $first->givePermissionTo('accounts.view');
        $second = Role::create(['finance_scope_id' => $scope->id, 'name' => 'second', 'guard_name' => 'web']);
        $second->givePermissionTo('transactions.view');
        $member = User::factory()->create(['status' => 'active']);
        $membership = FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $member->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($member, $scope, $first->id);

        return [$owner, $scope, $member, $membership, $first, $second];
    }
}
