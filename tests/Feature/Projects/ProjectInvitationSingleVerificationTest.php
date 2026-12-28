<?php

namespace Tests\Feature\Projects;

use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Models\FinanceScopeInvitation;
use Illuminate\Support\Facades\Hash;
use Tests\Support\ProjectFixture;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectInvitationSingleVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_accept_verifies_email_and_joins_once_and_retry_does_not_restore_removed_membership(): void
    {
        [$scope, $invitation, $user] = $this->invitation();
        $path = '/project-invitations/'.$invitation->plainToken;
        $this->actingAs($user)->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('invitation.requires_email_verification', false)->where('invitation.can_respond', true));
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $user->id]);

        $this->post($path.'/accept')->assertRedirect();
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active']);
        $this->post($path.'/accept')->assertRedirect();
        $this->assertSame(1, DB::table('finance_scope_access_audits')->where('invitation_id', $invitation->id)->where('action', 'invitation.accepted')->count());

        FinanceScopeMember::query()->where('finance_scope_id', $scope->id)->where('user_id', $user->id)->update(['status' => 'removed']);
        $this->post($path.'/accept')->assertForbidden();
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'removed']);
    }

    public function test_decline_does_not_verify_or_add_member(): void
    {
        [$scope, $invitation, $user] = $this->invitation();
        $this->actingAs($user)->post('/project-invitations/'.$invitation->plainToken.'/decline')->assertRedirect();
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $user->id]);
        $this->assertSame('declined', $invitation->fresh()->status);
    }

    public function test_existing_verification_is_preserved_and_changed_or_inactive_account_is_rejected(): void
    {
        [$scope, $invitation, $user] = $this->invitation();
        $path = '/project-invitations/'.$invitation->plainToken;
        $verifiedAt = now()->subDay()->startOfSecond();
        $user->forceFill(['email_verified_at' => $verifiedAt, 'status' => 'inactive'])->save();
        $this->actingAs($user)->post($path.'/accept')->assertForbidden();
        $user->forceFill(['status' => 'active', 'email' => 'changed@example.test'])->save();
        $this->post($path.'/accept')->assertForbidden();
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $user->id]);
        $user->forceFill(['email' => $invitation->email])->save();
        $user->forceFill(['email_verified_at' => $verifiedAt])->save();
        $this->post($path.'/accept')->assertRedirect();
        $this->assertSame($verifiedAt->toDateTimeString(), $user->fresh()->email_verified_at->toDateTimeString());
    }

    public function test_audit_failure_rolls_back_verification_and_membership(): void
    {
        [$scope, $invitation, $user] = $this->invitation();
        DB::unprepared("CREATE TRIGGER p08b_reject_accept BEFORE INSERT ON finance_scope_access_audits WHEN NEW.action = 'invitation.accepted' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        $this->actingAs($user)->post('/project-invitations/'.$invitation->plainToken.'/accept')->assertStatus(500);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $user->id]);
    }

    public function test_suspended_parent_prevents_accept_without_verifying_email(): void
    {
        [$scope, $invitation, $user] = $this->invitation();
        $scope->parent->update(['status' => 'suspended']);
        $path = '/project-invitations/'.$invitation->plainToken;
        $this->actingAs($user)->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('invitation.scope_available', false));
        $this->post($path.'/accept')->assertSessionHasErrors('invitation');
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $user->id]);
        $this->assertSame('pending', $invitation->fresh()->status);
    }

    public function test_pending_verification_mail_is_suppressed_after_accept_but_email_change_mail_is_not(): void
    {
        [, $invitation, $user] = $this->invitation();
        $token = 'verification-fixture-token';
        $base = ['user_id' => $user->id, 'source_email' => $user->email, 'locale' => 'en',
            'token_digest' => hash('sha256', $token), 'encrypted_token' => Crypt::encryptString($token),
            'expires_at' => now()->addDay(), 'status' => 'pending', 'attempts' => 0, 'max_attempts' => 3,
            'created_at' => now(), 'updated_at' => now()];
        $verify = DB::table('email_verification_deliveries')->insertGetId([...$base, 'email' => $user->email, 'purpose' => 'verify']);
        $changeToken = 'email-change-fixture-token';
        $change = DB::table('email_verification_deliveries')->insertGetId([...$base, 'email' => 'new-address@example.test', 'purpose' => 'change',
            'token_digest' => hash('sha256', $changeToken), 'encrypted_token' => Crypt::encryptString($changeToken)]);
        $this->actingAs($user)->post('/project-invitations/'.$invitation->plainToken.'/accept')->assertRedirect();
        $service = app(\App\Services\Identity\EmailVerificationService::class);
        $service->deliver($verify);
        $this->assertSame('superseded', DB::table('email_verification_deliveries')->where('id', $verify)->value('status'));
        Mail::assertNotSent(\App\Mail\EmailVerificationMail::class);
        $service->deliver($change);
        $this->assertSame('sent', DB::table('email_verification_deliveries')->where('id', $change)->value('status'));
        Mail::assertSent(\App\Mail\EmailVerificationMail::class, 1);
    }

    private function invitation(): array
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $user = User::factory()->create(['email' => 'project-unverified@example.test', 'status' => 'active', 'email_verified_at' => null]);
        $project = ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'P08 project', 'code' => 'p08-project']);
        $scope = $project->financeScope;
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $scope->id, 'name' => 'project-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('dashboard.view');
        $token = 'p08c-test-token';
        $invitation = FinanceScopeInvitation::create(['finance_scope_id' => $scope->id, 'email' => $user->email, 'role_id' => $role->id,
            'role_key' => $role->name, 'invited_by_user_id' => $owner->id, 'status' => 'pending', 'token_hash' => Hash::make($token),
            'token_digest' => hash('sha256', $token), 'expires_at' => now()->addDay()]);
        $invitation->plainToken = $token;
        return [$scope, $invitation, $user];
    }
}
