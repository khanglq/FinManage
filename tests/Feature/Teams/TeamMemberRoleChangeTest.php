<?php

namespace Tests\Feature\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Teams\TeamMemberRoleService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamMemberRoleChangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_members_page_shows_role_assignments_and_edit_options_for_manager(): void
    {
        [$owner, $member, $team, $membership, $roles] = $this->fixture();
        app(PermissionProvider::class)->assignRole($member, $team, $roles['team-treasurer']->id);
        $this->actingAs($owner)->get("/teams/{$team->code}/members")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Teams/Members')
                ->where('members.1.user_id', $member->id)
                ->has('members.1.roles', 2)
                ->where('members.1.can_edit_role', true)
                ->where('members.1.role_version', app(TeamMemberRoleService::class)->version($team, $membership))
                ->has('assignable_roles', 3)
                ->where('members.0.can_edit_role', false));
    }

    public function test_manager_only_receives_role_options_within_their_delegable_permissions(): void
    {
        [, $member, $team, , $roles] = $this->fixture();
        $manager = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $manager, 'team-admin');
        $roles['team-treasurer']->givePermissionTo('teams.contributions.settings.manage');
        app(PermissionProvider::class)->assignRole($member, $team, $roles['team-treasurer']->id);
        $response = $this->actingAs($manager)->get("/teams/{$team->code}/members")->assertOk();
        $payload = $response->original->getData()['page']['props'];
        $this->assertNotContains($roles['team-treasurer']->id, array_column($payload['assignable_roles'], 'id'));
        $target = collect($payload['members'])->firstWhere('user_id', $member->id);
        $this->assertContains($roles['team-member']->id, $target['editable_role_ids']);
        $this->assertNotContains($roles['team-treasurer']->id, $target['editable_role_ids']);
    }

    public function test_version_changes_when_the_members_scoped_role_set_changes(): void
    {
        [, $member, $team, $membership, $roles] = $this->fixture();
        $service = app(TeamMemberRoleService::class);
        $version = $service->version($team, $membership);
        $this->assertSame($version, $service->version($team, $membership));

        app(PermissionProvider::class)->assignRole($member, $team, $roles['team-treasurer']->id);

        $this->assertNotSame($version, $service->version($team, $membership));
    }

    public function test_changing_one_role_preserves_other_assignments_and_other_teams(): void
    {
        [$owner, $member, $team, $membership, $roles] = $this->fixture();
        $otherTeam = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Other team']);
        app(TeamScopeService::class)->addAcceptedMember($otherTeam, $member);
        $anotherMember = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $anotherMember);
        $anotherRoles = app(PermissionProvider::class)->roleIdsForUserInScope($anotherMember, $team);
        $otherRoles = app(PermissionProvider::class)->roleIdsForUserInScope($member, $otherTeam);
        app(PermissionProvider::class)->assignRole($member, $team, $roles['team-treasurer']->id);
        $version = app(TeamMemberRoleService::class)->version($team, $membership);

        $this->actingAs($owner)->patchJson("/teams/{$team->code}/members/{$member->id}/role", [
            'old_role_id' => $roles['team-member']->id,
            'new_role_id' => $roles['team-admin']->id,
            'version' => $version,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $actual = app(PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $team);
        sort($actual);
        $expected = [$roles['team-admin']->id, $roles['team-treasurer']->id];
        sort($expected);
        $this->assertSame($expected, $actual);
        $this->assertSame($otherRoles, app(PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $otherTeam));
        $this->assertSame($anotherRoles, app(PermissionProvider::class)->roleIdsForUserInScope($anotherMember->fresh(), $team));
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $team->id,
            'actor_user_id' => $owner->id, 'target_user_id' => $member->id, 'action' => 'member.role_changed']);
    }

    public function test_stale_role_change_does_not_modify_assignment(): void
    {
        [$owner, $member, $team, $membership, $roles] = $this->fixture();
        $before = app(PermissionProvider::class)->roleIdsForUserInScope($member, $team);
        $this->actingAs($owner)->patchJson("/teams/{$team->code}/members/{$member->id}/role", [
            'old_role_id' => $roles['team-member']->id, 'new_role_id' => $roles['team-admin']->id, 'version' => 'stale',
        ])->assertUnprocessable();
        $this->assertSame($before, app(PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $team));
        $this->assertSame(0, DB::table('finance_scope_access_audits')->where('finance_scope_id', $team->id)->count());
    }

    public function test_cannot_assign_owner_or_a_role_from_another_team(): void
    {
        [$owner, $member, $team, $membership, $roles] = $this->fixture();
        $service = app(TeamScopeService::class);
        $other = $service->createTeam($owner, ['name' => 'Other team']);
        $otherRole = $service->roleForKey($other, 'team-member');
        $ownerRole = $service->roleForKey($team, 'team-owner');
        $before = app(PermissionProvider::class)->roleIdsForUserInScope($member, $team);
        $version = app(TeamMemberRoleService::class)->version($team, $membership);
        foreach ([$ownerRole->id, $otherRole->id] as $newRoleId) {
            $this->actingAs($owner)->patchJson("/teams/{$team->code}/members/{$member->id}/role", [
                'old_role_id' => $roles['team-member']->id, 'new_role_id' => $newRoleId, 'version' => $version,
            ])->assertUnprocessable();
        }
        $this->assertSame($before, app(PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $team));
    }

    public function test_member_cannot_change_roles_without_management_permission(): void
    {
        [, $member, $team, $membership, $roles] = $this->fixture();
        $this->actingAs($member)->patchJson("/teams/{$team->code}/members/{$member->id}/role", [
            'old_role_id' => $roles['team-member']->id, 'new_role_id' => $roles['team-admin']->id,
            'version' => app(TeamMemberRoleService::class)->version($team, $membership),
        ])->assertForbidden();
        $this->assertSame([$roles['team-member']->id], app(PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $team));
    }

    public function test_audit_failure_rolls_back_the_changed_assignment(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite trigger used to inject an audit write failure.');
        }
        [$owner, $member, $team, $membership, $roles] = $this->fixture();
        app(PermissionProvider::class)->assignRole($member, $team, $roles['team-treasurer']->id);
        $before = app(PermissionProvider::class)->roleIdsForUserInScope($member, $team);
        $version = app(TeamMemberRoleService::class)->version($team, $membership);
        DB::unprepared("CREATE TRIGGER fail_team_role_audit BEFORE INSERT ON finance_scope_access_audits BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        try {
            app(TeamMemberRoleService::class)->change($owner, $team, $member,
                $roles['team-member']->id, $roles['team-admin']->id, $version);
            $this->fail('The audit failure must roll back role assignments.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('audit failure', $exception->getMessage());
        }
        $this->assertSame($before, app(PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $team));
        $this->assertSame(0, DB::table('finance_scope_access_audits')->where('finance_scope_id', $team->id)->count());
    }

    public function test_new_role_is_effective_on_the_next_request(): void
    {
        [$owner, $member, $team, $membership, $roles] = $this->fixture();
        $roles['team-member']->syncPermissions(['teams.view', 'accounts.view']);
        $roles['team-treasurer']->syncPermissions(['teams.view']);
        $this->actingAs($member)->get("/teams/{$team->code}/accounts")->assertOk();
        $this->actingAs($owner)->patchJson("/teams/{$team->code}/members/{$member->id}/role", [
            'old_role_id' => $roles['team-member']->id, 'new_role_id' => $roles['team-treasurer']->id,
            'version' => app(TeamMemberRoleService::class)->version($team, $membership),
        ])->assertRedirect();
        $this->assertFalse(app(PermissionProvider::class)->canInScope($member->fresh(), $team, 'accounts.view'));
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $member->id, 'status' => 'active']);
        $this->actingAs($member->fresh())->get("/teams/{$team->code}/accounts")->assertForbidden();
    }

    public function test_existing_target_role_and_missing_source_are_rejected_without_other_changes(): void
    {
        [$owner, $member, $team, $membership, $roles] = $this->fixture();
        $provider = app(PermissionProvider::class);
        $provider->assignRole($member, $team, $roles['team-treasurer']->id);
        $before = $provider->roleIdsForUserInScope($member, $team);
        $version = app(TeamMemberRoleService::class)->version($team, $membership);
        foreach ([[$roles['team-member']->id, $roles['team-treasurer']->id],
            [$roles['team-admin']->id, $roles['team-member']->id]] as [$old, $new]) {
            $this->actingAs($owner)->patchJson("/teams/{$team->code}/members/{$member->id}/role", [
                'old_role_id' => $old, 'new_role_id' => $new, 'version' => $version,
            ])->assertUnprocessable();
            $this->assertSame($before, $provider->roleIdsForUserInScope($member->fresh(), $team));
        }
    }

    public function test_a_manager_cannot_give_a_role_with_permissions_they_lack(): void
    {
        [$owner, $member, $team, $membership, $roles] = $this->fixture();
        $manager = User::factory()->create(['status' => 'active']);
        $teams = app(TeamScopeService::class);
        $teams->addAcceptedMember($team, $manager, 'team-admin');
        $roles['team-treasurer']->givePermissionTo('teams.contributions.settings.manage');
        $before = app(PermissionProvider::class)->roleIdsForUserInScope($member, $team);
        $this->actingAs($manager)->patchJson("/teams/{$team->code}/members/{$member->id}/role", [
            'old_role_id' => $roles['team-member']->id, 'new_role_id' => $roles['team-treasurer']->id,
            'version' => app(TeamMemberRoleService::class)->version($team, $membership),
        ])->assertUnprocessable();
        $this->assertSame($before, app(PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $team));
    }

    public function test_changes_preserve_direct_permissions(): void
    {
        [$owner, $member, $team, $membership, $roles] = $this->fixture();
        $permissionId = DB::table('permissions')->where('name', 'accounts.view')->value('id');
        DB::table('model_has_permissions')->insert(['permission_id' => $permissionId, 'model_type' => $member->getMorphClass(),
            'model_id' => $member->id, 'finance_scope_id' => $team->id, 'project_id' => 0]);
        $this->actingAs($owner)->patchJson("/teams/{$team->code}/members/{$member->id}/role", [
            'old_role_id' => $roles['team-member']->id, 'new_role_id' => $roles['team-treasurer']->id,
            'version' => app(TeamMemberRoleService::class)->version($team, $membership),
        ])->assertRedirect();
        $this->assertDatabaseHas('model_has_permissions', ['permission_id' => $permissionId,
            'model_type' => $member->getMorphClass(), 'model_id' => $member->id, 'finance_scope_id' => $team->id]);
    }

    public function test_removed_target_and_team_owner_cannot_be_changed(): void
    {
        [$owner, $member, $team, $membership, $roles] = $this->fixture();
        $service = app(TeamMemberRoleService::class);
        $version = $service->version($team, $membership);
        $membership->update(['status' => 'removed']);
        $this->actingAs($owner)->patchJson("/teams/{$team->code}/members/{$member->id}/role", [
            'old_role_id' => $roles['team-member']->id, 'new_role_id' => $roles['team-admin']->id, 'version' => $version,
        ])->assertNotFound();
        $ownerMembership = FinanceScopeMember::where('finance_scope_id', $team->id)->where('user_id', $owner->id)->firstOrFail();
        $ownerRole = app(TeamScopeService::class)->roleForKey($team, 'team-owner');
        $this->actingAs($owner)->patchJson("/teams/{$team->code}/members/{$owner->id}/role", [
            'old_role_id' => $ownerRole->id, 'new_role_id' => $roles['team-admin']->id,
            'version' => $service->version($team, $ownerMembership),
        ])->assertUnprocessable();
        $this->assertSame([$ownerRole->id], app(PermissionProvider::class)->roleIdsForUserInScope($owner->fresh(), $team));
    }

    private function fixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $service = app(TeamScopeService::class);
        $team = $service->createTeam($owner, ['name' => 'Role change team']);
        $membership = $service->addAcceptedMember($team, $member);
        $roles = [];
        foreach (['team-member', 'team-admin', 'team-treasurer'] as $key) {
            $roles[$key] = $service->roleForKey($team, $key);
        }

        return [$owner, $member, $team, $membership, $roles];
    }
}
