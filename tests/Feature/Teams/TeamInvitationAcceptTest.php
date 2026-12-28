<?php

namespace Tests\Feature\Teams;

use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Teams\TeamInvitationService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TeamInvitationAcceptTest extends TestCase
{
    use RefreshDatabase;

    public function test_registered_user_must_accept_invite_before_joining_team(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $invitee = User::factory()->create(['email' => 'member@example.test', 'status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Badminton Team']);

        $invitation = app(TeamInvitationService::class)->invite($team, $invitee->email, $owner, 'team-member');

        $this->assertFalse($this->activeMemberExists($team->id, $invitee->id));
        $this->assertFalse($this->roleAssignmentExists($team->id, $invitee->id));

        $this->actingAs($invitee)
            ->post("/team-invitations/{$invitation->plainToken}/accept")
            ->assertRedirect("/teams/{$team->code}");

        $this->assertDatabaseHas('finance_scope_invitations', [
            'id' => $invitation->id,
            'status' => 'accepted',
        ]);
        $this->assertTrue($this->activeMemberExists($team->id, $invitee->id));
        $this->assertTrue($this->roleAssignmentExists($team->id, $invitee->id));

        $this->actingAs($invitee)
            ->post("/team-invitations/{$invitation->plainToken}/accept")
            ->assertRedirect("/teams/{$team->code}");
        $this->assertSame(1, FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $invitee->id)->count());
    }

    public function test_decline_invite_does_not_create_active_member(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $invitee = User::factory()->create(['email' => 'member@example.test', 'status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Badminton Team']);
        $invitation = app(TeamInvitationService::class)->invite($team, $invitee->email, $owner, 'team-member');

        $this->actingAs($invitee)
            ->post("/team-invitations/{$invitation->plainToken}/decline")
            ->assertRedirect('/teams');

        $this->assertDatabaseHas('finance_scope_invitations', [
            'id' => $invitation->id,
            'status' => 'declined',
        ]);
        $this->assertFalse($this->activeMemberExists($team->id, $invitee->id));
        $this->assertFalse($this->roleAssignmentExists($team->id, $invitee->id));
    }

    public function test_wrong_user_expired_or_revoked_invite_cannot_be_accepted(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $invitee = User::factory()->create(['email' => 'member@example.test', 'status' => 'active']);
        $wrongUser = User::factory()->create(['email' => 'other@example.test', 'status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Badminton Team']);
        $service = app(TeamInvitationService::class);

        $wrongUserInvite = $service->invite($team, $invitee->email, $owner, 'team-member');
        $this->actingAs($wrongUser)
            ->post("/team-invitations/{$wrongUserInvite->plainToken}/accept")
            ->assertForbidden();

        $expiredInvite = $service->invite($team, 'expired@example.test', $owner, 'team-member');
        $expiredInvite->forceFill(['expires_at' => now()->subMinute()])->save();
        $expiredUser = User::factory()->create(['email' => 'expired@example.test', 'status' => 'active']);
        $this->actingAs($expiredUser)
            ->post("/team-invitations/{$expiredInvite->plainToken}/accept")
            ->assertForbidden();

        $revokedInvite = $service->invite($team, 'revoked@example.test', $owner, 'team-member');
        $service->revoke($revokedInvite, $owner);
        $revokedUser = User::factory()->create(['email' => 'revoked@example.test', 'status' => 'active']);
        $this->actingAs($revokedUser)
            ->post("/team-invitations/{$revokedInvite->plainToken}/accept")
            ->assertForbidden();
    }

    public function test_guest_can_open_unregistered_invite_without_being_joined(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Badminton Team']);
        $invitation = app(TeamInvitationService::class)->invite($team, 'new@example.test', $owner, 'team-member');

        $this->get("/team-invitations/{$invitation->plainToken}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Teams/Invitations/Accept')
                ->where('invitation.email', 'new@example.test')
                ->where('invitation.requires_registration', true)
            );

        $this->assertSame(0, FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->whereHas('user', fn ($query) => $query->where('email', 'new@example.test'))
            ->count());
    }

    public function test_unregistered_invitee_sets_own_profile_then_joins_team(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Badminton Team']);
        $invitation = app(TeamInvitationService::class)->invite($team, 'new@example.test', $owner, 'team-member');

        $this->post("/team-invitations/{$invitation->plainToken}/register", [
            'name' => 'New Member',
            'phone' => '0901234567',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertRedirect("/team-invitations/{$invitation->plainToken}");

        $member = User::query()->where('email', 'new@example.test')->firstOrFail();

        $this->assertAuthenticatedAs($member);
        $this->assertSame('New Member', $member->name);
        $this->assertSame('0901234567', $member->phone);
        $this->assertFalse($this->activeMemberExists($team->id, $member->id));
        $this->assertFalse($this->roleAssignmentExists($team->id, $member->id));
        $this->assertDatabaseHas('finance_scope_invitations', ['id' => $invitation->id, 'status' => 'pending']);
        $this->post("/team-invitations/{$invitation->plainToken}/accept")->assertRedirect("/teams/{$team->code}");
        $this->assertTrue($this->activeMemberExists($team->id, $member->id));
        $this->assertTrue($this->roleAssignmentExists($team->id, $member->id));
        $this->assertDatabaseHas('finance_scope_invitations', [
            'id' => $invitation->id,
            'status' => 'accepted',
        ]);
    }

    private function activeMemberExists(int $teamScopeId, int $userId): bool
    {
        return FinanceScopeMember::query()
            ->where('finance_scope_id', $teamScopeId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->exists();
    }

    private function roleAssignmentExists(int $teamScopeId, int $userId): bool
    {
        return DB::table('model_has_roles')
            ->where('finance_scope_id', $teamScopeId)
            ->where('model_type', User::class)
            ->where('model_id', $userId)
            ->exists();
    }
}
