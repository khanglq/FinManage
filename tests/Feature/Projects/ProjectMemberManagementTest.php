<?php

namespace Tests\Feature\Projects;

use App\Models\FinanceScopeInvitation;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\Projects\ProjectInvitationService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectMemberManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_manager_invites_member_before_they_become_project_member(): void
    {
        $fixture = $this->memberFixture();
        Mail::fake();
        $member = User::factory()->create(['email' => 'member@example.test']);

        $this->actingAs($fixture['manager'])
            ->get("/projects/{$fixture['project']->code}/members")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Members')
                ->where('project.id', $fixture['project']->id)
                ->has('roles', 3)
                ->has('members', 1)
                ->where('members.0.email', $fixture['manager']->email));

        $this->actingAs($fixture['manager'])
            ->post("/projects/{$fixture['project']->code}/members", [
                'email' => $member->email,
                'role_id' => $fixture['viewerRole']->id,
            ])
            ->assertRedirect();

        $this->assertProjectRoleMissing($member, $fixture['project'], $fixture['viewerRole']);
        $this->assertDatabaseHas('finance_scope_invitations', [
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'email' => 'member@example.test',
            'role_id' => $fixture['viewerRole']->id,
            'status' => 'pending',
        ]);

        $this->actingAs($fixture['manager'])
            ->get("/projects/{$fixture['project']->code}/members")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('members', 1)
                ->has('invitations', 1)
                ->where('invitations.0.email', $member->email)
                ->where('invitations.0.status', 'pending')
                ->where('invitations.0.role_id', $fixture['viewerRole']->id));
    }

    public function test_project_invitee_accepts_before_role_is_attached(): void
    {
        $fixture = $this->memberFixture();
        $member = User::factory()->create(['email' => 'member@example.test', 'status' => 'active']);
        $token = 'project-invitation-token';

        $invitation = FinanceScopeInvitation::query()->create([
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'email' => $member->email,
            'role_id' => $fixture['viewerRole']->id,
            'role_key' => $fixture['viewerRole']->name,
            'invited_by_user_id' => $fixture['manager']->id,
            'status' => 'pending',
            'token_hash' => Hash::make($token),
            'token_digest' => hash('sha256', $token),
            'expires_at' => now()->addDay(),
        ]);

        $this->assertProjectRoleMissing($member, $fixture['project'], $fixture['viewerRole']);

        $this->actingAs($member)
            ->post("/project-invitations/{$token}/accept")
            ->assertRedirect("/projects/{$fixture['project']->code}");

        $this->assertDatabaseHas('finance_scope_invitations', [
            'id' => $invitation->id,
            'status' => 'accepted',
        ]);
        $this->assertProjectRoleAttached($member, $fixture['project'], $fixture['viewerRole']);
    }

    public function test_project_invitee_can_decline_without_becoming_a_member(): void
    {
        $fixture = $this->memberFixture();
        Mail::fake();
        $member = User::factory()->create(['email' => 'member@example.test', 'status' => 'active']);
        $invitation = app(ProjectInvitationService::class)->invite(
            $fixture['project'],
            $member->email,
            $fixture['viewerRole'],
            $fixture['manager'],
        );

        $this->actingAs($member)
            ->post("/project-invitations/{$invitation->plainToken}/decline")
            ->assertRedirect('/personal/finance');

        $this->assertDatabaseHas('finance_scope_invitations', [
            'id' => $invitation->id,
            'status' => 'declined',
        ]);
        $this->assertProjectRoleMissing($member, $fixture['project'], $fixture['viewerRole']);
    }

    public function test_wrong_user_and_expired_project_invitations_are_rejected_and_successful_accept_can_be_retried(): void
    {
        $fixture = $this->memberFixture();
        Mail::fake();
        $service = app(ProjectInvitationService::class);
        $member = User::factory()->create(['email' => 'member@example.test', 'status' => 'active']);
        $wrongUser = User::factory()->create(['email' => 'other@example.test', 'status' => 'active']);

        $wrongUserInvitation = $service->invite(
            $fixture['project'],
            $member->email,
            $fixture['viewerRole'],
            $fixture['manager'],
        );
        $this->actingAs($wrongUser)
            ->post("/project-invitations/{$wrongUserInvitation->plainToken}/accept")
            ->assertForbidden();

        $expiredUser = User::factory()->create(['email' => 'expired@example.test', 'status' => 'active']);
        $expiredInvitation = $service->invite(
            $fixture['project'],
            $expiredUser->email,
            $fixture['viewerRole'],
            $fixture['manager'],
        );
        $expiredInvitation->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->actingAs($expiredUser)
            ->post("/project-invitations/{$expiredInvitation->plainToken}/accept")
            ->assertForbidden();

        $acceptedUser = User::factory()->create(['email' => 'accepted@example.test', 'status' => 'active']);
        $acceptedInvitation = $service->invite(
            $fixture['project'],
            $acceptedUser->email,
            $fixture['viewerRole'],
            $fixture['manager'],
        );
        $this->actingAs($acceptedUser)
            ->post("/project-invitations/{$acceptedInvitation->plainToken}/accept")
            ->assertRedirect("/projects/{$fixture['project']->code}");
        $this->actingAs($acceptedUser)
            ->post("/project-invitations/{$acceptedInvitation->plainToken}/accept")
            ->assertRedirect("/projects/{$fixture['project']->code}");
    }

    public function test_unregistered_project_invitee_sets_profile_before_becoming_a_member(): void
    {
        $fixture = $this->memberFixture();
        Mail::fake();
        $invitation = app(ProjectInvitationService::class)->invite(
            $fixture['project'],
            'new-member@example.test',
            $fixture['viewerRole'],
            $fixture['manager'],
        );

        $this->get("/project-invitations/{$invitation->plainToken}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Invitations/Accept')
                ->where('invitation.email', 'new-member@example.test')
                ->where('invitation.requires_registration', true));

        $this->post("/project-invitations/{$invitation->plainToken}/register", [
            'name' => 'New Project Member',
            'phone' => '0901234567',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertRedirect("/project-invitations/{$invitation->plainToken}");

        $member = User::query()->where('email', 'new-member@example.test')->firstOrFail();

        $this->assertAuthenticatedAs($member);
        $this->assertSame('New Project Member', $member->name);
        $this->assertSame('0901234567', $member->phone);
        $this->assertProjectRoleMissing($member, $fixture['project'], $fixture['viewerRole']);
        $this->assertDatabaseHas('finance_scope_invitations', ['id' => $invitation->id, 'status' => 'pending']);
        $this->post("/project-invitations/{$invitation->plainToken}/accept")->assertRedirect("/projects/{$fixture['project']->code}");
        $this->assertProjectRoleAttached($member, $fixture['project'], $fixture['viewerRole']);
        $this->assertDatabaseHas('finance_scope_invitations', [
            'id' => $invitation->id,
            'status' => 'accepted',
        ]);
    }

    public function test_project_manager_can_update_and_remove_accepted_project_members(): void
    {
        $fixture = $this->memberFixture();
        $member = User::factory()->create(['email' => 'member@example.test']);
        $this->attachProjectRole($member, $fixture['project'], $fixture['viewerRole']);

        $this->actingAs($fixture['manager'])
            ->patch("/projects/{$fixture['project']->code}/members/{$member->id}", [
                'role_id' => $fixture['editorRole']->id,
            ])
            ->assertRedirect();

        $this->assertProjectRoleAttached($member, $fixture['project'], $fixture['editorRole']);
        $this->assertProjectRoleMissing($member, $fixture['project'], $fixture['viewerRole']);

        $this->actingAs($fixture['manager'])
            ->delete("/projects/{$fixture['project']->code}/members/{$member->id}")
            ->assertRedirect();

        $this->assertProjectRoleMissing($member, $fixture['project'], $fixture['editorRole']);
    }

    public function test_project_member_assignment_rejects_roles_outside_current_project(): void
    {
        $fixture = $this->memberFixture();
        $member = User::factory()->create(['email' => 'member@example.test']);
        $globalRole = Role::create(['name' => 'global-reader', 'guard_name' => 'web']);
        $otherProject = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $fixture['manager']->id,
            'name' => 'Project B',
            'code' => 'PROJECT-B',
        ])->refresh();
        $otherProjectRole = Role::create([
            'project_id' => $otherProject->id,
            'finance_scope_id' => $otherProject->finance_scope_id,
            'name' => 'other-project-reader',
            'guard_name' => 'web',
        ]);

        $this->actingAs($fixture['manager'])
            ->post("/projects/{$fixture['project']->code}/members", [
                'email' => $member->email,
                'role_id' => $globalRole->id,
            ])
            ->assertSessionHasErrors('role_id');

        $this->actingAs($fixture['manager'])
            ->post("/projects/{$fixture['project']->code}/members", [
                'email' => $member->email,
                'role_id' => $otherProjectRole->id,
            ])
            ->assertSessionHasErrors('role_id');
    }

    public function test_project_member_guard_keeps_at_least_one_project_manager(): void
    {
        $fixture = $this->memberFixture();

        $this->actingAs($fixture['manager'])
            ->patch("/projects/{$fixture['project']->code}/members/{$fixture['manager']->id}", [
                'role_id' => $fixture['viewerRole']->id,
            ])
            ->assertSessionHasErrors('member');

        $this->actingAs($fixture['manager'])
            ->delete("/projects/{$fixture['project']->code}/members/{$fixture['manager']->id}")
            ->assertSessionHasErrors('member');

        $backupManager = User::factory()->create();
        $backupRole = Role::create([
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'project-backup-manager',
            'guard_name' => 'web',
        ]);
        $backupRole->givePermissionTo('projects.members.manage');
        $this->attachProjectRole($backupManager, $fixture['project'], $backupRole);

        $this->actingAs($fixture['manager'])
            ->delete("/projects/{$fixture['project']->code}/members/{$fixture['manager']->id}")
            ->assertRedirect();

        $this->assertProjectRoleMissing($fixture['manager'], $fixture['project'], $fixture['managerRole']);
    }

    /**
     * @return array<string, mixed>
     */
    private function memberFixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A'])->refresh();
        $manager = User::factory()->create();

        $managerRole = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-member-manager',
            'guard_name' => 'web',
            'display_name' => 'Project Member Manager',
        ]);
        $managerRole->givePermissionTo(['projects.view', 'projects.members.manage', 'projects.roles.manage', 'dashboard.view', 'transactions.view']);
        $this->attachProjectRole($manager, $project, $managerRole);

        $viewerRole = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-viewer',
            'guard_name' => 'web',
            'display_name' => 'Project Viewer',
        ]);
        $viewerRole->givePermissionTo('dashboard.view');

        $editorRole = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-editor',
            'guard_name' => 'web',
            'display_name' => 'Project Editor',
        ]);
        $editorRole->givePermissionTo(['dashboard.view', 'transactions.view']);

        return [
            'project' => $project,
            'manager' => $manager,
            'managerRole' => $managerRole,
            'viewerRole' => $viewerRole,
            'editorRole' => $editorRole,
        ];
    }

    private function assertProjectRoleAttached(User $user, Project $project, Role $role): void
    {
        $this->assertDatabaseHas('model_has_roles', [
            'role_id' => $role->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
        ]);
    }

    private function assertProjectRoleMissing(User $user, Project $project, Role $role): void
    {
        $this->assertDatabaseMissing('model_has_roles', [
            'role_id' => $role->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
        ]);
    }

    private function attachProjectRole(User $user, Project $project, Role $role): void
    {
        FinanceScopeMember::query()->firstOrCreate([
            'finance_scope_id' => $project->finance_scope_id,
            'user_id' => $user->id,
        ], ['status' => 'active']);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
    }
}
