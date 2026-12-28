<?php

namespace Tests\Feature\Teams;

use App\Mail\EmailVerificationMail;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Teams\TeamInvitationService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamInvitationSingleVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unverified_account_accepts_once_without_a_second_verification_mail(): void
    {
        [$invitee, $team, $invitation] = $this->fixture();
        $token = $invitation->plainToken;
        $this->actingAs($invitee)->get("/team-invitations/{$token}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('invitation.can_respond', true)
                ->where('invitation.requires_email_verification', false));
        $this->assertNull($invitee->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id]);
        $this->post("/team-invitations/{$token}/accept")->assertRedirect("/teams/{$team->code}");
        $this->assertNotNull($invitee->fresh()->email_verified_at);
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id, 'status' => 'active']);
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $team->id,
            'invitation_id' => $invitation->id, 'target_user_id' => $invitee->id, 'action' => 'invitation.accepted']);
        $this->assertSame(0, DB::table('email_verification_deliveries')->where('user_id', $invitee->id)->count());
        Mail::assertNotSent(EmailVerificationMail::class);
        $verifiedAt = $invitee->fresh()->email_verified_at->toISOString();
        $this->post("/team-invitations/{$token}/accept")->assertRedirect("/teams/{$team->code}");
        $this->assertSame($verifiedAt, $invitee->fresh()->email_verified_at->toISOString());
        $this->assertSame(1, DB::table('finance_scope_access_audits')->where('invitation_id', $invitation->id)->where('action', 'invitation.accepted')->count());
        $this->assertSame(1, FinanceScopeMember::where('finance_scope_id', $team->id)->where('user_id', $invitee->id)->count());
    }

    public function test_declining_does_not_verify_email_or_create_membership(): void
    {
        [$invitee, $team, $invitation] = $this->fixture();
        $this->actingAs($invitee)->post("/team-invitations/{$invitation->plainToken}/decline")->assertRedirect();
        $this->assertNull($invitee->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id]);
        $this->assertSame('declined', $invitation->fresh()->status);
    }

    public function test_audit_failure_rolls_back_verification_membership_and_invitation(): void
    {
        if (DB::getDriverName() !== 'sqlite') $this->markTestSkipped('SQLite trigger injects the audit failure.');
        [$invitee, $team, $invitation] = $this->fixture();
        DB::unprepared("CREATE TRIGGER fail_team_invite_audit BEFORE INSERT ON finance_scope_access_audits BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        try {
            app(TeamInvitationService::class)->accept($invitation->plainToken, $invitee);
            $this->fail('Audit failure must roll back acceptance.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('audit failure', $exception->getMessage());
        }
        $this->assertNull($invitee->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id]);
        $this->assertSame('pending', $invitation->fresh()->status);
    }

    public function test_retry_does_not_restore_membership_that_was_removed_after_acceptance(): void
    {
        [$invitee, $team, $invitation] = $this->fixture();
        $token = $invitation->plainToken;
        $this->actingAs($invitee)->post("/team-invitations/{$token}/accept")->assertRedirect();
        FinanceScopeMember::where('finance_scope_id', $team->id)->where('user_id', $invitee->id)->update(['status' => 'removed']);
        $this->post("/team-invitations/{$token}/accept")->assertForbidden();
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id, 'status' => 'removed']);
    }

    public function test_verified_account_keeps_its_original_verification_time(): void
    {
        [$invitee, $team, $invitation] = $this->fixture();
        $invitee->forceFill(['email_verified_at' => now()->subDays(3)])->save();
        $before = $invitee->fresh()->email_verified_at->toISOString();
        $this->actingAs($invitee)->post("/team-invitations/{$invitation->plainToken}/accept")->assertRedirect("/teams/{$team->code}");
        $this->assertSame($before, $invitee->fresh()->email_verified_at->toISOString());
        Mail::assertNotSent(EmailVerificationMail::class);
    }

    public function test_wrong_inactive_or_changed_email_cannot_be_verified_by_the_invitation(): void
    {
        [$invitee, $team, $invitation] = $this->fixture();
        $wrong = User::factory()->create(['status' => 'active', 'email_verified_at' => null]);
        $token = $invitation->plainToken;
        $this->actingAs($wrong)->post("/team-invitations/{$token}/accept")->assertForbidden();
        $this->assertNull($wrong->fresh()->email_verified_at);
        $invitee->update(['status' => 'inactive']);
        $this->actingAs($invitee)->post("/team-invitations/{$token}/accept")->assertForbidden();
        $invitee->update(['status' => 'active', 'email' => 'changed@example.test']);
        $this->actingAs($invitee->fresh())->post("/team-invitations/{$token}/accept")->assertForbidden();
        $this->assertNull($invitee->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id]);
        $this->assertSame('pending', $invitation->fresh()->status);
    }

    public function test_expired_or_revoked_invitation_cannot_verify_the_user(): void
    {
        [$invitee, $team, $invitation] = $this->fixture();
        $token = $invitation->plainToken;
        $invitation->forceFill(['expires_at' => now()->subSecond()])->save();
        $this->actingAs($invitee)->post("/team-invitations/{$token}/accept")->assertForbidden();
        $this->assertNull($invitee->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id]);
        $invitation->forceFill(['status' => 'revoked', 'expires_at' => now()->addHour()])->save();
        $this->post("/team-invitations/{$token}/accept")->assertForbidden();
        $this->assertNull($invitee->fresh()->email_verified_at);
    }

    private function fixture(): array
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $invitee = User::factory()->create(['status' => 'active', 'email_verified_at' => null]);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Single verification Team']);
        $invitation = app(TeamInvitationService::class)->invite($team, $invitee->email, $owner);
        return [$invitee, $team, $invitation];
    }
}
