<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Mail\OrganizationInvitationMail;
use App\Models\FinanceScopeMember;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Invitations\InvitationMailDelivery;
use App\Services\Organizations\OrganizationInvitationService;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class OrganizationInvitationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_invite_and_accept_commit_membership_and_role_for_the_verified_email(): void
    {
        [$owner, $scope, $role] = $this->organization();
        Mail::fake();
        $invitee = User::factory()->create(['email' => 'guest@example.test', 'status' => 'active']);
        $service = app(OrganizationInvitationService::class);
        $invitation = $service->invite($scope, ' GUEST@example.test ', $role->id, $owner);

        $this->assertSame('guest@example.test', $invitation->email);
        $this->assertTrue(Hash::check($invitation->plainToken, $invitation->token_hash));
        $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $invitation->id, 'status' => 'sent']);
        $service->accept($invitation->plainToken, $invitee);
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $invitee->id, 'status' => 'active']);
        $this->assertContains($role->id, app(PermissionProvider::class)->roleIdsForUserInScope($invitee, $scope));
        $this->assertSame('accepted', $invitation->refresh()->status);
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $scope->id, 'actor_user_id' => $owner->id, 'action' => 'invitation.issued']);
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $scope->id, 'actor_user_id' => $invitee->id, 'target_user_id' => $invitee->id, 'action' => 'invitation.accepted']);
    }

    public function test_mail_delivery_uses_organization_invitation_and_correct_link(): void
    {
        [$owner, $scope, $role] = $this->organization();
        Mail::fake();
        $invitation = app(OrganizationInvitationService::class)->invite($scope, 'invited@example.test', $role->id, $owner);
        $deliveryId = DB::table('invitation_mail_deliveries')->where('invitation_id', $invitation->id)->value('id');
        app(InvitationMailDelivery::class)->deliver($deliveryId);

        Mail::assertSent(OrganizationInvitationMail::class, fn ($mail): bool => str_ends_with($mail->inviteUrl, '/organization-invitations/'.$invitation->plainToken));
        $this->assertDatabaseHas('invitation_mail_deliveries', ['id' => $deliveryId, 'status' => 'sent']);
    }

    public function test_mail_waits_for_outer_transaction_to_commit(): void
    {
        [$owner, $scope, $role] = $this->organization();
        Mail::fake();
        DB::transaction(function () use ($owner, $scope, $role): void {
            $invitation = app(OrganizationInvitationService::class)->invite($scope, 'later@example.test', $role->id, $owner);
            $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $invitation->id, 'status' => 'pending']);
            Mail::assertNothingSent();
        });
        Mail::assertSent(OrganizationInvitationMail::class);
    }

    public function test_wrong_user_and_expired_or_revoked_token_cannot_join(): void
    {
        [$owner, $scope, $role] = $this->organization();
        $invitee = User::factory()->create(['email' => 'invited@example.test', 'status' => 'active']);
        $other = User::factory()->create(['email' => 'other@example.test', 'status' => 'active']);
        $service = app(OrganizationInvitationService::class);
        $invitation = $service->invite($scope, $invitee->email, $role->id, $owner);
        $token = $invitation->plainToken;
        try {
            $service->accept($token, $other);
            $this->fail('Another user must not accept the invitation.');
        } catch (AuthorizationException) {
            $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $other->id]);
        }
        $service->revoke($invitation, $owner);
        try {
            $service->accept($token, $invitee);
            $this->fail('A revoked invitation must not be accepted.');
        } catch (AuthorizationException) {
            $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $invitee->id]);
        }
        $expired = $service->invite($scope, $invitee->email, $role->id, $owner);
        $expiredToken = $expired->plainToken;
        $expired->update(['expires_at' => now()->subSecond()]);
        $this->expectException(AuthorizationException::class);
        $service->accept($expiredToken, $invitee);
    }

    public function test_existing_active_membership_is_not_replaced_by_an_invitation(): void
    {
        [$owner, $scope, $role] = $this->organization();
        $invitee = User::factory()->create(['email' => 'existing@example.test', 'status' => 'active']);
        $service = app(OrganizationInvitationService::class);
        $invitation = $service->invite($scope, $invitee->email, $role->id, $owner);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $invitee->id, 'status' => 'active']);
        $this->expectException(ValidationException::class);
        $service->accept($invitation->plainToken, $invitee);
    }

    public function test_resend_preserves_token_and_decline_prevents_acceptance(): void
    {
        [$owner, $scope, $role] = $this->organization();
        Mail::fake();
        $user = User::factory()->create(['email' => 'decline@example.test', 'status' => 'active']);
        $service = app(OrganizationInvitationService::class);
        $invitation = $service->invite($scope, $user->email, $role->id, $owner);
        $token = $invitation->plainToken;
        $hash = $invitation->token_hash;
        $service->resend($invitation, $owner);
        $this->assertSame($hash, $invitation->refresh()->token_hash);
        $service->decline($token, $user);
        $this->assertSame('declined', $invitation->refresh()->status);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $user->id]);
        $this->expectException(AuthorizationException::class);
        $service->accept($token, $user);
    }

    private function organization(): array
    {
        $this->seed(PermissionSeeder::class);
        Permission::query()->firstOrCreate(['name' => 'organizations.invitations.manage', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'invitation-org']);
        Role::query()->where('finance_scope_id', $scope->id)->where('name', 'organization-owner')->firstOrFail()
            ->givePermissionTo('organizations.invitations.manage');
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'reviewer', 'guard_name' => 'web']);
        $role->givePermissionTo('accounts.view');

        return [$owner, $scope, $role];
    }
}
