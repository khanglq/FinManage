<?php

namespace App\Services\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Invitations\InvitationLifetime;
use App\Services\Invitations\InvitationMailDelivery;
use App\Services\Invitations\InvitationTokenLookup;
use App\Services\Scopes\IdentityTransactionPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OrganizationInvitationService
{
    public function invite(FinanceScope $organization, string $email, int $roleId, User $actor): FinanceScopeInvitation
    {
        $email = Str::lower(trim($email));
        Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:255']])->validate();
        $expires = app(InvitationLifetime::class)->expiresAt();
        $delivery = app(InvitationMailDelivery::class);
        $maxAttempts = $delivery->maxAttempts();
        $token = Str::random(64);

        return DB::transaction(function () use ($organization, $email, $roleId, $actor, $expires, $delivery, $maxAttempts, $token): FinanceScopeInvitation {
            $guard = app(OrganizationMemberAccessGuard::class);
            $scope = $guard->lock($actor, $organization, 'organizations.invitations.manage');
            $role = Role::query()->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($roleId);
            $guard->assertRoleDelegable($actor, $scope, $role);
            $existingId = User::query()->whereRaw('LOWER(email) = ?', [$email])->value('id');
            if ($existingId && FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $existingId)->where('status', 'active')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['email' => __('lang.invitation_already_organization_member')]);
            }
            $attributes = ['role_id' => $role->id, 'role_key' => $role->name, 'invited_by_user_id' => $actor->id,
                'status' => 'pending', 'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token),
                'expires_at' => $expires, 'accepted_at' => null, 'declined_at' => null, 'revoked_at' => null];
            $invitation = FinanceScopeInvitation::query()->where('finance_scope_id', $scope->id)
                ->whereRaw('LOWER(email) = ?', [$email])->where('status', 'pending')->lockForUpdate()->first();
            if ($invitation) {
                $invitation->update($attributes);
            } else {
                try {
                    $invitation = FinanceScopeInvitation::query()->create(['finance_scope_id' => $scope->id, 'email' => $email, ...$attributes]);
                } catch (UniqueConstraintViolationException) {
                    throw ValidationException::withMessages(['email' => __('lang.invitation_pending_exists')]);
                }
            }
            $invitation->plainToken = $token;
            $delivery->enqueue($invitation, $token, $maxAttempts);
            app(OrganizationAccessAudit::class)->record($scope, $actor, 'invitation.issued', roleId: (int) $role->id, invitationId: (int) $invitation->id);

            return $invitation;
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function accept(string $token, User $user): FinanceScopeInvitation
    {
        $invitation = app(InvitationTokenLookup::class)->find($token);
        if (! $invitation || ! in_array($invitation->status, ['pending', 'accepted'], true)
            || $invitation->financeScope->type !== FinanceScopeType::Organization) {
            throw new AuthorizationException(__('lang.invitation_invalid'));
        }
        if ($invitation->expires_at->lessThanOrEqualTo(now())) {
            throw new AuthorizationException(__('lang.invitation_expired_message'));
        }
        $this->authorizeInvitee($invitation, $user);

        return DB::transaction(function () use ($invitation, $user, $token): FinanceScopeInvitation {
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($invitation->finance_scope_id);
            app(OrganizationMemberAccessGuard::class)->assertInvitationAvailable($scope);
            $invitation = FinanceScopeInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->authorizeInvitee($invitation, $user);
            if (! Hash::check($token, $invitation->token_hash) || $invitation->expires_at->lessThanOrEqualTo(now())) {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }
            if ($invitation->status === 'accepted') {
                $acceptedByUser = DB::table('finance_scope_access_audits')->where('finance_scope_id', $scope->id)
                    ->where('invitation_id', $invitation->id)->where('target_user_id', $user->id)
                    ->where('action', 'invitation.accepted')->exists();
                $activeMember = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                    ->where('user_id', $user->id)->where('status', 'active')->lockForUpdate()->exists();
                if (! $acceptedByUser || ! $activeMember) {
                    throw new AuthorizationException(__('lang.invitation_invalid'));
                }

                return $invitation;
            }
            if ($invitation->status !== 'pending') {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }
            $role = Role::query()->where('finance_scope_id', $scope->id)->where('name', $invitation->role_key)
                ->where('name', '!=', 'organization-owner')->where('is_system', false)->lockForUpdate()->find($invitation->role_id);
            if (! $role) {
                throw ValidationException::withMessages(['role_id' => __('lang.invitation_role_invalid')]);
            }
            $membership = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)->where('user_id', $user->id)->lockForUpdate()->first();
            if ($membership?->status === 'active') {
                throw ValidationException::withMessages(['invitation' => __('lang.invitation_already_organization_member')]);
            }
            if ($user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }
            $claimed = FinanceScopeInvitation::query()->whereKey($invitation->id)->where('status', 'pending')
                ->where('token_hash', $invitation->token_hash)->where('expires_at', '>', now())
                ->update(['status' => 'accepted', 'accepted_at' => now(), 'declined_at' => null, 'revoked_at' => null]);
            if ($claimed !== 1) {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }
            if ($membership) {
                $membership->update(['status' => 'active', 'joined_at' => $membership->joined_at ?? now(), 'removed_at' => null]);
            } else {
                FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active', 'joined_at' => now()]);
            }
            $permissions = app(PermissionProvider::class);
            if ($permissions->hasRoleAssignment($user, $scope)) {
                $permissions->replaceRole($user, $scope, $role->id);
            } else {
                $permissions->assignRole($user, $scope, $role->id);
            }
            app(OrganizationAccessAudit::class)->record($scope, $user, 'invitation.accepted', targetUserId: (int) $user->id,
                roleId: (int) $role->id, invitationId: (int) $invitation->id);

            return $invitation->refresh();
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function revoke(FinanceScopeInvitation $invitation, User $actor): FinanceScopeInvitation
    {
        return DB::transaction(function () use ($invitation, $actor): FinanceScopeInvitation {
            $scope = app(OrganizationMemberAccessGuard::class)->lock($actor, $invitation->financeScope, 'organizations.invitations.manage');
            $changed = FinanceScopeInvitation::query()->whereKey($invitation->id)->where('finance_scope_id', $scope->id)
                ->where('status', 'pending')->where('token_hash', $invitation->token_hash)
                ->update(['status' => 'revoked', 'revoked_at' => now()]);
            if ($changed !== 1) {
                throw ValidationException::withMessages(['invitation' => __('lang.invitation_cannot_revoke')]);
            }
            app(OrganizationAccessAudit::class)->record($scope, $actor, 'invitation.revoked', roleId: (int) $invitation->role_id, invitationId: (int) $invitation->id);

            return $invitation->refresh();
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function resend(FinanceScopeInvitation $invitation, User $actor): void
    {
        DB::transaction(function () use ($invitation, $actor): void {
            $guard = app(OrganizationMemberAccessGuard::class);
            $scope = $guard->lock($actor, $invitation->financeScope, 'organizations.invitations.manage');
            $current = FinanceScopeInvitation::query()->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($invitation->id);
            if ($current->status !== 'pending' || $current->token_hash !== $invitation->token_hash) {
                throw ValidationException::withMessages(['invitation' => __('lang.invitation_resend_unavailable')]);
            }
            $role = Role::query()->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($current->role_id);
            $guard->assertRoleDelegable($actor, $scope, $role);
            app(InvitationMailDelivery::class)->resend($current);
            app(OrganizationAccessAudit::class)->record($scope, $actor, 'invitation.resent', roleId: (int) $role->id, invitationId: (int) $current->id);
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function decline(string $token, User $user): FinanceScopeInvitation
    {
        $invitation = $this->resolve($token);
        $this->authorizeInvitee($invitation, $user);

        return DB::transaction(function () use ($invitation, $user, $token): FinanceScopeInvitation {
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($invitation->finance_scope_id);
            app(OrganizationMemberAccessGuard::class)->assertInvitationAvailable($scope);
            $current = FinanceScopeInvitation::query()->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($invitation->id);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->authorizeInvitee($current, $user);
            if (! Hash::check($token, $current->token_hash)) {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }
            $claimed = FinanceScopeInvitation::query()->whereKey($current->id)->where('status', 'pending')
                ->where('token_hash', $current->token_hash)->where('expires_at', '>', now())
                ->update(['status' => 'declined', 'declined_at' => now()]);
            if ($claimed !== 1) {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }
            app(OrganizationAccessAudit::class)->record($scope, $user, 'invitation.declined', targetUserId: (int) $user->id,
                roleId: (int) $current->role_id, invitationId: (int) $current->id);

            return $current->refresh();
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function resolve(string $token): FinanceScopeInvitation
    {
        $invitation = app(InvitationTokenLookup::class)->find($token);
        if (! $invitation || $invitation->status !== 'pending' || $invitation->financeScope->type !== FinanceScopeType::Organization) {
            throw new AuthorizationException(__('lang.invitation_invalid'));
        }
        if ($invitation->expires_at->lessThanOrEqualTo(now())) {
            throw new AuthorizationException(__('lang.invitation_expired_message'));
        }

        return $invitation;
    }

    private function authorizeInvitee(FinanceScopeInvitation $invitation, User $user): void
    {
        if ($user->trashed() || $user->status !== 'active') {
            throw new AuthorizationException(__('lang.invitation_account_inactive'));
        }
        if (Str::lower(trim($user->email)) !== Str::lower(trim($invitation->email))) {
            throw new AuthorizationException(__('lang.invitation_wrong_email'));
        }
    }
}
