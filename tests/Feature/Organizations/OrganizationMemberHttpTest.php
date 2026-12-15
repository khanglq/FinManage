<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\OrganizationMembershipService;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationMemberHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_manages_members_and_issues_invitation_in_scope(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'member-http']);
        $first = Role::create(['finance_scope_id' => $scope->id, 'name' => 'first', 'guard_name' => 'web']);
        $first->givePermissionTo('accounts.view');
        $second = Role::create(['finance_scope_id' => $scope->id, 'name' => 'second', 'guard_name' => 'web']);
        $second->givePermissionTo('transactions.view');
        $membership = FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $member->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($member, $scope, $first->id);
        $path = '/organizations/'.$scope->code.'/members';
        $this->actingAs($owner)->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Organizations/Members')->has('members', 2));
        $this->patch($path.'/'.$membership->id, ['role_id' => $second->id, 'version' => app(OrganizationMembershipService::class)->version($scope, $membership)])->assertSessionHasNoErrors();
        $this->assertSame([$second->id], app(PermissionProvider::class)->roleIdsForUserInScope($member, $scope));
        $this->post('/organizations/'.$scope->code.'/invitations', ['email' => 'new@example.test', 'role_id' => $first->id])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('finance_scope_invitations', ['finance_scope_id' => $scope->id, 'email' => 'new@example.test', 'status' => 'pending']);
    }

    public function test_invitation_only_manager_cannot_see_members_or_edit_roles(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $manager = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'invite-only-http']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'invite-manager', 'guard_name' => 'web']);
        $role->givePermissionTo('organizations.invitations.manage');
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $manager->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($manager, $scope, $role->id);
        $this->actingAs($manager)->get('/organizations/'.$scope->code.'/members')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canMembers', false)->where('canInvitations', true)->has('members', 0));
        $this->get('/organizations/'.$scope->code.'/roles')->assertForbidden();
        $this->patchJson('/organizations/'.$scope->code.'/members/1', ['role_id' => $role->id, 'version' => 'old'])->assertForbidden();
    }
}
