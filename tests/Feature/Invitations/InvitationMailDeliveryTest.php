<?php

namespace Tests\Feature\Invitations;

use App\Mail\TeamInvitationMail;
use App\Models\User;
use App\Services\Invitations\InvitationMailDelivery;
use App\Services\Teams\TeamInvitationService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InvitationMailDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivery_is_persisted_and_retry_uses_original_token_and_expiry(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        config(['finmanage.mail.max_retries_after_first_attempt' => 2]);
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Delivery team']);
        $invitation = app(TeamInvitationService::class)->invite($team, 'delivery@example.test', $owner);
        $delivery = DB::table('invitation_mail_deliveries')->where('invitation_id', $invitation->id)->first();

        $this->assertNotNull($delivery);
        $this->assertSame('sent', $delivery->status);
        $this->assertSame(3, $delivery->max_attempts);
        $this->assertStringNotContainsString($invitation->plainToken, $delivery->encrypted_token);
        $originalHash = $invitation->token_hash;
        $originalExpiry = $invitation->expires_at->toDateTimeString();

        app(TeamInvitationService::class)->resend($invitation, $owner);
        $this->assertSame($originalHash, $invitation->fresh()->token_hash);
        $this->assertSame($originalExpiry, $invitation->fresh()->expires_at->toDateTimeString());
        $this->assertSame(2, DB::table('invitation_mail_deliveries')->where('id', $delivery->id)->value('attempts'));
        Mail::assertSent(TeamInvitationMail::class, 2);
        Mail::assertSent(TeamInvitationMail::class, fn ($mail) => Hash::check($mail->plainToken, $originalHash));
    }

    public function test_failed_send_is_retried_from_durable_record_without_reissuing(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Retry team']);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('transport failed'));
        Mail::shouldReceive('getDefaultDriver')->andReturn('array');
        $invitation = app(TeamInvitationService::class)->invite($team, 'retry@example.test', $owner);
        $delivery = DB::table('invitation_mail_deliveries')->where('invitation_id', $invitation->id)->first();
        $this->assertSame('pending', $delivery->status);
        $this->assertSame(1, $delivery->attempts);

        Mail::fake();
        app(InvitationMailDelivery::class)->deliver($delivery->id);
        $this->assertSame('sent', DB::table('invitation_mail_deliveries')->where('id', $delivery->id)->value('status'));
        $this->assertTrue(Hash::check($invitation->plainToken, $invitation->fresh()->token_hash));
        Mail::assertSent(TeamInvitationMail::class, fn ($mail) => $mail->plainToken === $invitation->plainToken);
    }

    public function test_outdated_delivery_is_not_sent_after_reissue(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Reissue team']);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('transport failed'));
        Mail::shouldReceive('getDefaultDriver')->andReturn('array');
        $first = app(TeamInvitationService::class)->invite($team, 'reissue-delivery@example.test', $owner);
        $delivery = DB::table('invitation_mail_deliveries')->where('invitation_id', $first->id)->first();
        Mail::fake();
        $second = app(TeamInvitationService::class)->invite($team, 'reissue-delivery@example.test', $owner);
        app(InvitationMailDelivery::class)->deliver($delivery->id);

        $this->assertNotSame($first->plainToken, $second->plainToken);
        $this->assertSame('superseded', DB::table('invitation_mail_deliveries')->where('id', $delivery->id)->value('status'));
        Mail::assertSent(TeamInvitationMail::class, 1);
    }

    public function test_scheduler_recovers_an_expired_lease_and_honors_retry_limit(): void
    {
        $this->seed(PermissionSeeder::class);
        config(['finmanage.mail.max_retries_after_first_attempt' => 1]);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('transport failed'));
        Mail::shouldReceive('getDefaultDriver')->andReturn('array');
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Lease team']);
        $invitation = app(TeamInvitationService::class)->invite($team, 'lease@example.test', $owner);
        $delivery = DB::table('invitation_mail_deliveries')->where('invitation_id', $invitation->id)->first();
        DB::table('invitation_mail_deliveries')->where('id', $delivery->id)->update([
            'status' => 'sending', 'lease_token' => 'abandoned', 'locked_until' => now()->subSecond(),
        ]);
        Mail::fake();
        $this->artisan('invitations:deliver')->assertSuccessful();
        $this->assertSame('sent', DB::table('invitation_mail_deliveries')->where('id', $delivery->id)->value('status'));
        $this->assertSame(2, DB::table('invitation_mail_deliveries')->where('id', $delivery->id)->value('attempts'));
        $this->expectException(ValidationException::class);
        app(TeamInvitationService::class)->resend($invitation, $owner);
    }

    public function test_invalid_retry_configuration_does_not_create_invitation(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Invalid config']);
        config(['finmanage.mail.max_retries_after_first_attempt' => '-1']);
        try {
            app(TeamInvitationService::class)->invite($team, 'bad-config@example.test', $owner);
            $this->fail('Invalid retry setting was accepted.');
        } catch (\InvalidArgumentException) {
            $this->assertDatabaseMissing('finance_scope_invitations', ['email' => 'bad-config@example.test']);
            Mail::assertNothingSent();
        }
    }

    public function test_resend_of_pending_delivery_does_not_require_an_unchanged_update_to_affect_a_row(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Pending delivery']);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('transport failed'));
        Mail::shouldReceive('getDefaultDriver')->andReturn('array');
        $invitation = app(TeamInvitationService::class)->invite($team, 'pending-resend@example.test', $owner);
        $hash = $invitation->token_hash;
        Mail::fake();

        app(TeamInvitationService::class)->resend($invitation, $owner);

        $this->assertSame($hash, $invitation->fresh()->token_hash);
        $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $invitation->id, 'status' => 'sent', 'attempts' => 2]);
        Mail::assertSent(TeamInvitationMail::class, 1);
    }
}
