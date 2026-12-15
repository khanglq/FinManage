<?php

namespace App\Services\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\FinanceScopeMember;
use App\Models\Project;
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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ProjectInvitationService
{
    public function __construct(private readonly PermissionProvider $permissions) {}

    public function invite(
        Project $project,
        string $email,
        Role $role,
        User $inviter,
    ): FinanceScopeInvitation {
        $scope = $project->financeScope()->firstOrFail();
        $this->assertProjectScope($scope);
        $this->assertProjectRole($project, $role);
        $this->authorizeInvitationManagement($scope, $inviter);
        $delivery = app(InvitationMailDelivery::class);
        $maxAttempts = $delivery->maxAttempts();

        $normalizedEmail = Str::lower(trim($email));
        $existingUserId = User::query()
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->value('id');

        if ($existingUserId && FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
            ->where('user_id', $existingUserId)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages([
                'email' => __('lang.project_member_already_exists'),
            ]);
        }

        $plainToken = Str::random(64);
        $attributes = [
            'role_id' => $role->id,
            'role_key' => $role->name,
            'invited_by_user_id' => $inviter->id,
            'status' => 'pending',
            'token_hash' => Hash::make($plainToken),
            'token_digest' => hash('sha256', $plainToken),
            'expires_at' => app(InvitationLifetime::class)->expiresAt(),
            'accepted_at' => null,
            'declined_at' => null,
            'revoked_at' => null,
        ];

        return DB::transaction(function () use ($project, $role, $inviter, $normalizedEmail, $existingUserId, $attributes, $plainToken, $delivery, $maxAttempts): FinanceScopeInvitation {
            $guard = app(ProjectMemberAccessGuard::class);
            [$project, $scope] = $guard->lock($inviter, $project);
            $role = Role::query()->where('project_id', $project->id)->where('finance_scope_id', $scope->id)
                ->lockForUpdate()->findOrFail($role->id);
            $guard->assertRoleDelegable($inviter, $project, $role);
            if ($existingUserId && FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $existingUserId)->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['email' => __('lang.project_member_already_exists')]);
            }
            $attributes['role_key'] = $role->name;
            $invitation = FinanceScopeInvitation::query()
                ->where('finance_scope_id', $scope->id)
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
                        'finance_scope_id' => $scope->id,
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

    public function accept(string $plainToken, User $user): FinanceScopeInvitation
    {
        $invitation = $this->resolve($plainToken);
        $this->authorizeInvitee($invitation, $user);

        return DB::transaction(function () use ($invitation, $user, $plainToken): FinanceScopeInvitation {
            $project = Project::query()->where('finance_scope_id', $invitation->finance_scope_id)->lockForUpdate()->firstOrFail();
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($project->finance_scope_id);
            app(ProjectMemberAccessGuard::class)->assertInvitationAvailable($project, $scope);
            $invitation = FinanceScopeInvitation::query()->with(['financeScope', 'role'])->lockForUpdate()->findOrFail($invitation->id);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($invitation->status !== 'pending' || ! Hash::check($plainToken, $invitation->token_hash) || $invitation->expires_at->lessThanOrEqualTo(now())) {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }
            $this->authorizeInvitee($invitation, $user);
            $role = $invitation->role;

            if (! $role instanceof Role) {
                throw ValidationException::withMessages([
                    'role' => __('lang.project_invitation_role_missing'),
                ]);
            }

            $this->assertProjectRole($project, $role);
            $activeMember = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $user->id)->where('status', 'active')->lockForUpdate()->exists();
            if ($activeMember) {
                throw ValidationException::withMessages(['invitation' => __('lang.project_member_already_exists')]);
            }
            $claimed = FinanceScopeInvitation::query()->whereKey($invitation->id)->where('status', 'pending')
                ->where('token_hash', $invitation->token_hash)->where('expires_at', '>', now())
                ->update(['status' => 'accepted', 'accepted_at' => now(), 'declined_at' => null, 'revoked_at' => null]);
            if ($claimed !== 1) {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }
            $membership = FinanceScopeMember::query()->firstOrCreate(
                ['finance_scope_id' => $invitation->finance_scope_id, 'user_id' => $user->id],
                ['status' => 'active', 'joined_at' => now()],
            );
            if (! $membership->wasRecentlyCreated) {
                $membership->update(['status' => 'active', 'joined_at' => $membership->joined_at ?? now(), 'removed_at' => null]);
            }
            $this->replaceProjectMemberRole($project, $user, $role);

            return $invitation->refresh();
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function resend(FinanceScopeInvitation $invitation, User $actor): void
    {
        $scope = $invitation->financeScope;
        $this->assertProjectScope($scope);
        $this->authorizeInvitationManagement($scope, $actor);
        $project = $this->projectForInvitation($invitation);

        DB::transaction(function () use ($invitation, $actor, $project): void {
            $guard = app(ProjectMemberAccessGuard::class);
            [$project, $scope] = $guard->lock($actor, $project);
            $current = FinanceScopeInvitation::query()->where('finance_scope_id', $scope->id)
                ->lockForUpdate()->findOrFail($invitation->id);
            if ($current->status !== 'pending' || $current->token_hash !== $invitation->token_hash) {
                throw ValidationException::withMessages(['invitation' => __('lang.invitation_resend_unavailable')]);
            }
            $role = Role::query()->where('project_id', $project->id)->where('finance_scope_id', $scope->id)
                ->lockForUpdate()->findOrFail($current->role_id);
            $guard->assertRoleDelegable($actor, $project, $role);
            app(InvitationMailDelivery::class)->resend($current);
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function revoke(FinanceScopeInvitation $invitation, User $actor): FinanceScopeInvitation
    {
        $scope = $invitation->financeScope;
        $this->assertProjectScope($scope);
        $this->authorizeInvitationManagement($scope, $actor);

        $project = $this->projectForInvitation($invitation);

        return DB::transaction(function () use ($invitation, $actor, $project): FinanceScopeInvitation {
            [, $scope] = app(ProjectMemberAccessGuard::class)->lock($actor, $project);
            $revoked = FinanceScopeInvitation::query()->whereKey($invitation->id)
                ->where('finance_scope_id', $scope->id)->where('status', 'pending')
                ->where('token_hash', $invitation->token_hash)
                ->update(['status' => 'revoked', 'revoked_at' => now()]);
            if ($revoked !== 1) {
                throw ValidationException::withMessages(['invitation' => __('lang.invitation_cannot_revoke')]);
            }

            return $invitation->refresh();
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function decline(string $plainToken, User $user): FinanceScopeInvitation
    {
        $invitation = $this->resolve($plainToken);
        $this->authorizeInvitee($invitation, $user);

        return DB::transaction(function () use ($invitation, $user, $plainToken): FinanceScopeInvitation {
            $project = Project::query()->where('finance_scope_id', $invitation->finance_scope_id)->lockForUpdate()->firstOrFail();
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($project->finance_scope_id);
            app(ProjectMemberAccessGuard::class)->assertInvitationAvailable($project, $scope);
            $current = FinanceScopeInvitation::query()->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($invitation->id);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->authorizeInvitee($current, $user);
            if (! Hash::check($plainToken, $current->token_hash)) {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }
            $claimed = FinanceScopeInvitation::query()->whereKey($current->id)->where('status', 'pending')
                ->where('token_hash', $current->token_hash)->where('expires_at', '>', now())
                ->update(['status' => 'declined', 'declined_at' => now()]);
            if ($claimed !== 1) {
                throw new AuthorizationException(__('lang.invitation_invalid'));
            }

            return $current->refresh();
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function resolve(string $plainToken): FinanceScopeInvitation
    {
        $invitation = app(InvitationTokenLookup::class)->find($plainToken);

        if (! $invitation || $invitation->status !== 'pending') {
            throw new AuthorizationException(__('lang.invitation_invalid'));
        }

        if ($invitation->expires_at->lessThanOrEqualTo(now())) {
            DB::transaction(function () use ($invitation): void {
                $project = Project::query()->where('finance_scope_id', $invitation->finance_scope_id)->lockForUpdate()->first();
                if (! $project) return;
                $scope = FinanceScope::query()->lockForUpdate()->find($project->finance_scope_id);
                $parent = $scope ? FinanceScope::query()->whereKey($scope->parent_scope_id)->sharedLock()->first() : null;
                if (! $scope || $scope->type !== FinanceScopeType::Project || $scope->status !== 'active'
                    || ! $parent || $parent->type !== FinanceScopeType::Organization || $parent->status !== 'active') return;
                FinanceScopeInvitation::query()->whereKey($invitation->id)->where('status', 'pending')
                    ->where('token_hash', $invitation->token_hash)->where('expires_at', '<=', now())
                    ->update(['status' => 'expired']);
            }, attempts: app(IdentityTransactionPolicy::class)->attempts());

            throw new AuthorizationException(__('lang.invitation_expired_message'));
        }

        $this->assertProjectScope($invitation->financeScope);

        return $invitation;
    }

    public function projectForInvitation(FinanceScopeInvitation $invitation): Project
    {
        return Project::query()
            ->where('finance_scope_id', $invitation->finance_scope_id)
            ->firstOrFail();
    }

    private function authorizeInvitee(FinanceScopeInvitation $invitation, User $user): void
    {
        if ($user->trashed() || $user->status !== 'active' || $user->email_verified_at === null) {
            throw new AuthorizationException(__('lang.invitation_account_inactive'));
        }
        if (Str::lower($user->email) !== Str::lower($invitation->email)) {
            throw new AuthorizationException(__('lang.invitation_wrong_email'));
        }
    }

    private function authorizeInvitationManagement(FinanceScope $scope, User $actor): void
    {
        $allowed = $this->permissions->canInScope($actor, $scope, 'projects.members.manage');

        if (! $allowed) {
            throw new AuthorizationException;
        }
    }

    private function assertProjectScope(FinanceScope $scope): void
    {
        $type = $scope->type instanceof FinanceScopeType ? $scope->type->value : (string) $scope->type;

        if ($type !== FinanceScopeType::Project->value) {
            throw ValidationException::withMessages([
                'project' => __('lang.finance_scope_project_required'),
            ]);
        }
    }

    private function assertProjectRole(Project $project, Role $role): void
    {
        if ((int) $role->project_id !== (int) $project->id
            || (int) $role->finance_scope_id !== (int) $project->finance_scope_id) {
            throw ValidationException::withMessages([
                'role_id' => __('validation.exists', ['attribute' => 'role_id']),
            ]);
        }
    }

    private function replaceProjectMemberRole(Project $project, User $member, Role $role): void
    {
        $scope = $project->financeScope()->firstOrFail();
        if ($this->permissions->hasRoleAssignment($member, $scope)) {
            $this->permissions->replaceRole($member, $scope, $role->id);
        } else {
            $this->permissions->assignRole($member, $scope, $role->id);
        }
    }
}
