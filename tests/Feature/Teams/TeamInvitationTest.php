<?php

namespace Tests\Feature\Teams;

use App\Mail\TeamInvitationMail;
use App\Models\FinanceScopeInvitation;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Teams\TeamInvitationService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TeamInvitationTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_member_and_invitation_schema_exists(): void
    {
        $this->assertTrue(Schema::hasColumns('finance_scope_members', [
            'finance_scope_id',
            'user_id',
            'status',
            'joined_at',
            'removed_at',
        ]));

        $this->assertTrue(Schema::hasColumns('finance_scope_invitations', [
            'finance_scope_id',
            'email',
            'role_id',
            'role_key',
            'invited_by_user_id',
            'status',
            'token_hash',
            'expires_at',
            'accepted_at',
            'declined_at',
            'revoked_at',
        ]));
    }

    public function test_invite_stores_hashed_token_and_sends_mail(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Badminton Team']);

        $invitation = app(TeamInvitationService::class)->invite(
            $team,
            'NewMember@Example.TEST',
            $owner,
            'team-member',
        );

        $this->assertSame('newmember@example.test', $invitation->email);
        $this->assertSame('pending', $invitation->status);
        $this->assertNotEmpty($invitation->plainToken);
        $this->assertNotSame($invitation->plainToken, $invitation->token_hash);
        $this->assertTrue(Hash::check($invitation->plainToken, $invitation->token_hash));

        Mail::assertSent(TeamInvitationMail::class, function (TeamInvitationMail $mail) use ($invitation): bool {
            return $mail->hasTo('newmember@example.test')
                && $mail->plainToken === $invitation->plainToken;
        });
    }

    public function test_duplicate_pending_invite_is_reused_instead_of_duplicated(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Badminton Team']);
        $service = app(TeamInvitationService::class);

        $first = $service->invite($team, 'member@example.test', $owner, 'team-member');
        $second = $service->invite($team, 'MEMBER@example.test', $owner, 'team-member');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, FinanceScopeInvitation::query()
            ->where('finance_scope_id', $team->id)
            ->where('email', 'member@example.test')
            ->where('status', 'pending')
            ->count());
    }

    public function test_active_member_is_unique_inside_team_scope(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Badminton Team']);

        FinanceScopeMember::query()->create([
            'finance_scope_id' => $team->id,
            'user_id' => $member->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        FinanceScopeMember::query()->create([
            'finance_scope_id' => $team->id,
            'user_id' => $member->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
    }
}
