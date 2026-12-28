<?php

namespace App\Services\Teams;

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
use App\Services\Organizations\OrganizationAccessAudit;
use App\Services\Scopes\IdentityTransactionPolicy;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class TeamInvitationService
{
    public function __construct(
        private readonly TeamScopeService $teamScopeService,
        private readonly PermissionProvider $permissions,
    ) {}

    public function invite(
        FinanceScope $team,
        string $email,
        User $inviter,
        ?string $roleKey = 'team-member',
    ): FinanceScopeInvitation {
        $this->assertTeam($team);
        $this->authorizeInvitationManagement($team, $inviter);
        $expiresAt = app(InvitationLifetime::class)->expiresAt();
        $delivery = app(InvitationMailDelivery::class);
        $maxAttempts = $delivery->maxAttempts();

        $normalizedEmail = Str::lower(trim($email));
        $roleKey = $roleKey ?: 'team-member';

        $existingUserId = User::query()
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->value('id');

        if ($existingUserId && FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('user_id', $existingUserId)
            ->where('status', 'active')
            ->exists()) {
            throw ValidationException::withMessages([
                'email' => __('lang.invitation_already_team_member'),
            ]);
        }

        $plainToken = Str::random(64);

        return DB::transaction(function () use ($team, $inviter, $roleKey, $normalizedEmail, $existingUserId, $expiresAt, $plainToken, $delivery, $maxAttempts): FinanceScopeInvitation {
            $guard = app(TeamInvitationAccessGuard::class);
            $team = $guard->lock($inviter, $team);
            $role = $this->teamScopeService->roleForKey($team, $roleKey);
            $role = Role::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($role->id);
            $guard->assertRoleDelegable($inviter, $team, $role);
            if ($existingUserId && FinanceScopeMember::query()->where('finance_scope_id', $team->id)
                ->where('user_id', $existingUserId)->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['email' => __('lang.invitation_already_team_member')]);
            }
            $attributes = [
                'role_id' => $role->id, 'role_key' => $roleKey, 'invited_by_user_id' => $inviter->id,
                'status' => 'pending', 'token_hash' => Hash::make($plainToken),
                'token_digest' => hash('sha256', $plainToken), 'expires_at' => $expiresAt,
                'accepted_at' => null, 'declined_at' => null, 'revoked_at' => null,
            ];
            $invitation = FinanceScopeInvitation::query()
                ->where('finance_scope_id', $team->id)
                ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                ->where('status', 'pending')
                ->first();

            if ($invitation) {
                $updated = FinanceScopeInvitation::query()->whereKey($invitation->id)->where('status', 'pending')
                    ->where('token_hash', $invitation->token_hash)->update($attributes);
                if ($updated !== 1) {
                    throw ValidationException::withMessages(['invitation' => __('lang.invitation_changed_refresh')]);
                }
                $invitation->refresh();
            } else {
                try {
                    $invitation = FinanceScopeInvitation::query()->create([
                        'finance_scope_id' => $team->id,
                        'email' => $normalizedEmail,
                        ...$attributes,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw ValidationException::withMessages(['email' => __('lang.invitation_pending_exists')]);
                }
            }

            $invitation->plainToken = $plainToken;
            $delivery->enqueue($invitation, $plainToken, $maxAttempts);

            return $invitation;
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function resend(FinanceScopeInvitation $invitation, User $actor): void
    {
        $this->assertTeam($invitation->financeScope);
        $this->authorizeInvitationManagement($invitation->financeScope, $actor);
        DB::transaction(function () use ($invitation, $actor): void {
            $guard = app(TeamInvitationAccessGuard::class);
            $team = $guard->lock($actor, $invitation->financeScope);
            $current = FinanceScopeInvitation::query()->where('finance_scope_id', $team->id)
                ->lockForUpdate()->findOrFail($invitation->id);
            if ($current->status !== 'pending' || $current->token_hash !== $invitation->token_hash) {
                throw ValidationException::withMessages(['invitation' => __('lang.invitation_resend_unavailable')]);
            }
            $role = Role::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($current->role_id);
            $guard->assertRoleDelegable($actor, $team, $role);
            app(InvitationMailDelivery::class)->resend($current);
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function accept(string $plainToken, User $user): FinanceScopeInvitation
    {
        $invitation = app(InvitationTokenLookup::class)->find($plainToken);
        if (! $invitation || ! in_array($invitation->status, ['pending', 'accepted'], true)) {
            throw new AuthorizationException(__('lang.invitation_invalid'));
        }
        if ($invitation->status === 'pending' && $invitation->expires_at->lessThanOrEqualTo(now())) {
            $this->resolve($plainToken); // Preserve the existing expired-status handling.
        }
        $this->assertTeam($invitation->financeScope);
        $this->authorizeInvitee($invitation, $user);

        return DB::transaction(function () use ($invitation, $user, $plainToken): FinanceScopeInvitation {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($invitation->finance_scope_id);
            app(TeamInvitationAccessGuard::class)->assertActive($team);
            $invitation = FinanceScopeInvitation::query()->with(['financeScope', 'role'])->lockForUpdate()->findOrFail($invitation->id);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if (! Hash::check($plainToken, $invitation->token_hash) || $invitation->expires_at->lessThanOrEqualTo(now())) {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }
            $this->authorizeInvitee($invitation, $user);
            if ($invitation->status === 'accepted') {
                $acceptedByUser = DB::table('finance_scope_access_audits')->where('finance_scope_id', $team->id)
                    ->where('invitation_id', $invitation->id)->where('target_user_id', $user->id)
                    ->where('action', 'invitation.accepted')->exists();
                $activeMember = FinanceScopeMember::query()->where('finance_scope_id', $team->id)
                    ->where('user_id', $user->id)->where('status', 'active')->lockForUpdate()->exists();
                if (! $acceptedByUser || ! $activeMember) throw new AuthorizationException(__('lang.invitation_invalid'));
                return $invitation;
            }
            if ($invitation->status !== 'pending') throw new AuthorizationException(__('lang.invitation_invalid'));
            $role = Role::query()->where('finance_scope_id', $team->id)->where('name', $invitation->role_key)
                ->where('name', '!=', 'team-owner')->lockForUpdate()->find($invitation->role_id);
            if (! $role) {
                throw ValidationException::withMessages(['role_key' => __('lang.invitation_role_invalid')]);
            }
            $activeMember = FinanceScopeMember::query()->where('finance_scope_id', $team->id)
                ->where('user_id', $user->id)->where('status', 'active')->lockForUpdate()->exists();
            if ($activeMember) {
                throw ValidationException::withMessages(['invitation' => __('lang.invitation_already_team_member')]);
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
            $this->teamScopeService->addAcceptedMember(
                $team,
                $user,
                $invitation->role_key ?: 'team-member',
            );
            app(OrganizationAccessAudit::class)->record($team, $user, 'invitation.accepted', targetUserId: (int) $user->id,
                roleId: (int) $role->id, invitationId: (int) $invitation->id);

            return $invitation->refresh();
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function decline(string $plainToken, User $user): FinanceScopeInvitation
    {
        $invitation = $this->resolve($plainToken);
        $this->authorizeInvitee($invitation, $user);

        return app(ScopeWriteFence::class)->run([(int) $invitation->finance_scope_id], function () use ($invitation, $plainToken, $user): FinanceScopeInvitation {
            $team = FinanceScope::query()->findOrFail($invitation->finance_scope_id);
            $current = FinanceScopeInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->authorizeInvitee($current, $user);
            if (! Hash::check($plainToken, $current->token_hash)) {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }
            $claimed = FinanceScopeInvitation::query()->whereKey($current->id)->where('finance_scope_id', $team->id)
                ->where('status', 'pending')->where('token_hash', $current->token_hash)->where('expires_at', '>', now())
                ->update(['status' => 'declined', 'declined_at' => now()]);
            if ($claimed !== 1) {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }

            return $current->refresh();
        });
    }

    public function revoke(FinanceScopeInvitation $invitation, User $actor): FinanceScopeInvitation
    {
        $team = $invitation->financeScope;
        $this->assertTeam($team);
        $this->authorizeInvitationManagement($team, $actor);

        return DB::transaction(function () use ($invitation, $actor, $team): FinanceScopeInvitation {
            $team = app(TeamInvitationAccessGuard::class)->lock($actor, $team);
            $revoked = FinanceScopeInvitation::query()->whereKey($invitation->id)->where('finance_scope_id', $team->id)
                ->where('status', 'pending')->where('token_hash', $invitation->token_hash)
                ->update(['status' => 'revoked', 'revoked_at' => now()]);
            if ($revoked !== 1) {
                throw ValidationException::withMessages(['invitation' => __('lang.invitation_cannot_revoke')]);
            }

            return $invitation->refresh();
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function resolve(string $plainToken): FinanceScopeInvitation
    {
        $invitation = app(InvitationTokenLookup::class)->find($plainToken);

        if (! $invitation || $invitation->status !== 'pending') {
            throw new AuthorizationException(__('lang.invitation_invalid'));
        }

        if ($invitation->expires_at->lessThanOrEqualTo(now())) {
            try {
                app(ScopeWriteFence::class)->run([(int) $invitation->finance_scope_id], fn (): bool =>
                    FinanceScopeInvitation::query()->whereKey($invitation->id)->where('status', 'pending')
                        ->where('token_hash', $invitation->token_hash)->where('expires_at', '<=', now())
                        ->update(['status' => 'expired']) === 1,
                    didWrite: static fn (bool $updated): bool => $updated);
            } catch (ConflictHttpException) {
                // Expiry is already effective; defer only the status write until the fence clears.
            }

            throw new AuthorizationException(__('lang.invitation_expired_message'));
        }

        $this->assertTeam($invitation->financeScope);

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

    private function authorizeInvitationManagement(FinanceScope $team, User $actor): void
    {
        $allowed = $this->permissions->canInScope($actor, $team, 'teams.invitations.manage');

        if (! $allowed) {
            throw new AuthorizationException;
        }
    }

    private function assertTeam(FinanceScope $scope): void
    {
        $type = $scope->type instanceof FinanceScopeType ? $scope->type->value : (string) $scope->type;

        if ($type !== FinanceScopeType::Team->value) {
            throw ValidationException::withMessages([
                'team' => __('lang.finance_scope_team_required'),
            ]);
        }
    }
}
