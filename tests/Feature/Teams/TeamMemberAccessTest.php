<?php

namespace Tests\Feature\Teams;

use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Teams\TeamInvitationService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TeamMemberAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_and_accepted_member_can_open_team_but_pending_invite_and_outsider_cannot(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $invitee = User::factory()->create(['email' => 'member@example.test', 'status' => 'active']);
        $outsider = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Badminton Team']);
        $invitation = app(TeamInvitationService::class)->invite($team, $invitee->email, $owner, 'team-member');

        $this->actingAs($owner)
            ->get("/teams/{$team->code}/members")
            ->assertOk()
            ->assertSee('Badminton Team');

        $this->actingAs($invitee)
            ->get("/teams/{$team->code}")
            ->assertNotFound();

        $this->actingAs($outsider)
            ->get("/teams/{$team->code}")
            ->assertNotFound();

        app(TeamInvitationService::class)->accept($invitation->plainToken, $invitee);

        $this->actingAs($invitee)
            ->get("/teams/{$team->code}")
            ->assertOk()
            ->assertSee('Badminton Team');
    }

    public function test_removed_member_and_member_of_another_team_cannot_access_team(): void
    {
        $this->seed(PermissionSeeder::class);
        $ownerA = User::factory()->create(['status' => 'active']);
        $ownerB = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $teamA = app(TeamScopeService::class)->createTeam($ownerA, ['name' => 'Team A']);
        $teamB = app(TeamScopeService::class)->createTeam($ownerB, ['name' => 'Team B']);

        app(TeamScopeService::class)->addAcceptedMember($teamA, $member, 'team-member');

        $this->actingAs($member)
            ->get("/teams/{$teamA->code}")
            ->assertOk();
        $this->actingAs($member)
            ->get("/teams/{$teamB->code}")
            ->assertNotFound();

        FinanceScopeMember::query()
            ->where('finance_scope_id', $teamA->id)
            ->where('user_id', $member->id)
            ->update([
                'status' => 'removed',
                'removed_at' => now(),
            ]);

        $this->actingAs($member)
            ->get("/teams/{$teamA->code}")
            ->assertNotFound();
    }

    public function test_member_without_invitation_manage_permission_cannot_invite(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Badminton Team']);

        app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');

        $this->actingAs($member)
            ->post("/teams/{$team->code}/invitations", [
                'email' => 'new@example.test',
                'role_key' => 'team-member',
            ])
            ->assertForbidden();
    }
}
