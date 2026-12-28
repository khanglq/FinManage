<?php

namespace Tests\Feature\Organizations;

use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\OrganizationInvitationService;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationInvitationSingleVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_accept_verifies_email_and_joins_once_and_retry_does_not_restore_removed_membership(): void
    {
        [$scope, $invitation, $user] = $this->invitation();
        $path = '/organization-invitations/'.$invitation->plainToken;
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
        $this->actingAs($user)->post('/organization-invitations/'.$invitation->plainToken.'/decline')->assertRedirect();
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $user->id]);
        $this->assertSame('declined', $invitation->fresh()->status);
    }

    public function test_existing_verification_is_preserved_and_changed_or_inactive_account_is_rejected(): void
    {
        [$scope, $invitation, $user] = $this->invitation();
        $path = '/organization-invitations/'.$invitation->plainToken;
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
        $this->actingAs($user)->post('/organization-invitations/'.$invitation->plainToken.'/accept')->assertStatus(500);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $user->id]);
    }

    private function invitation(): array
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $user = User::factory()->create(['email' => 'org-unverified@example.test', 'status' => 'active', 'email_verified_at' => null]);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'single-verification-org']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'reader', 'guard_name' => 'web']);
        $role->givePermissionTo('accounts.view');
        $invitation = app(OrganizationInvitationService::class)->invite($scope, $user->email, $role->id, $owner);

        return [$scope, $invitation, $user];
    }
}
