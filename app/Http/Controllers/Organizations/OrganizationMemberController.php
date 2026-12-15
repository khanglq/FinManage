<?php

namespace App\Http\Controllers\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Services\Invitations\InvitationManagementVersion;
use App\Services\Organizations\OrganizationInvitationService;
use App\Services\Organizations\OrganizationMemberAccessGuard;
use App\Services\Organizations\OrganizationMembershipService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationMemberController extends Controller
{
    public function index(Request $request, FinanceScope $organization): Response
    {
        $actor = $request->user();
        $provider = app(PermissionProvider::class);
        $canMembers = $provider->canInScope($actor, $organization, 'organizations.members.manage');
        $canInvitations = $provider->canInScope($actor, $organization, 'organizations.invitations.manage');
        abort_unless(($canMembers || $canInvitations) && $organization->members()->where('user_id', $actor->id)->where('status', 'active')->exists(), 403);
        $roleIds = DB::transaction(function () use ($actor, $organization, $canMembers): array {
            $guard = app(OrganizationMemberAccessGuard::class);
            $scope = $guard->lock($actor, $organization, $canMembers ? 'organizations.members.manage' : 'organizations.invitations.manage');

            return Role::query()->where('finance_scope_id', $scope->id)->orderBy('id')->get()->filter(function (Role $role) use ($guard, $actor, $scope): bool {
                try {
                    $guard->assertRoleDelegable($actor, $scope, $role);

                    return true;
                } catch (ValidationException) {
                    return false;
                }
            })->pluck('id')->map(fn ($id) => (int) $id)->all();
        });
        $roles = Role::query()->whereIn('id', $roleIds)->orderBy('display_name')->get(['id', 'name', 'display_name']);
        $members = $canMembers ? $organization->members()->where('status', 'active')->with('user')->orderBy('id')->get()->filter(fn ($member) => $member->user)
            ->map(function (FinanceScopeMember $member) use ($organization, $provider, $actor, $roleIds): array {
                $assigned = array_map('intval', $provider->roleIdsForUserInScope($member->user, $organization));

                return ['id' => $member->id, 'name' => $member->user->name, 'email' => $member->user->email, 'role_ids' => $assigned,
                    'is_owner' => (int) $member->user_id === (int) $organization->owner_user_id,
                    'roles' => Role::query()->whereIn('id', array_intersect($assigned, $roleIds))->get(['name', 'display_name']),
                    'version' => app(OrganizationMembershipService::class)->version($organization, $member),
                    'can_edit' => (int) $member->user_id !== (int) $organization->owner_user_id && (int) $member->user_id !== (int) $actor->id
                        && count(array_diff($assigned, $roleIds)) === 0];
            })->values() : [];
        $invitations = $canInvitations ? $organization->invitations()->with('role')->orderByDesc('id')->get()->map(fn ($invitation) => [
            'id' => $invitation->id, 'email' => $invitation->email, 'role' => $invitation->role?->display_name,
            'status' => $invitation->status, 'expires_at' => $invitation->expires_at?->toISOString(), 'version' => $invitation->managementVersion(),
            'can_manage' => $invitation->status === 'pending' && in_array((int) $invitation->role_id, $roleIds, true),
        ])->values() : [];

        return Inertia::render('Organizations/Members', ['organization' => $organization->only('id', 'name', 'code', 'status'),
            'members' => $members, 'roles' => $roles, 'invitations' => $invitations, 'canMembers' => $canMembers, 'canInvitations' => $canInvitations]);
    }

    public function update(Request $request, FinanceScope $organization, FinanceScopeMember $member, OrganizationMembershipService $service): RedirectResponse
    {
        $data = $request->validate(['role_id' => ['required', 'integer'], 'version' => ['required', 'string']]);
        $service->changeRole($request->user(), $organization, $member, Role::query()->findOrFail($data['role_id']), $data['version']);

        return back()->with('success', __('lang.organization_member_updated'));
    }

    public function destroy(Request $request, FinanceScope $organization, FinanceScopeMember $member, OrganizationMembershipService $service): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'string']]);
        $service->remove($request->user(), $organization, $member, $data['version']);

        return back()->with('success', __('lang.organization_member_removed'));
    }

    public function invite(Request $request, FinanceScope $organization, OrganizationInvitationService $service): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'role_id' => ['required', 'integer']]);
        $service->invite($organization, $data['email'], (int) $data['role_id'], $request->user());

        return back()->with('success', __('lang.organization_invitation_sent'));
    }

    public function resend(Request $request, FinanceScope $organization, FinanceScopeInvitation $invitation, OrganizationInvitationService $service): RedirectResponse
    {
        abort_unless((int) $invitation->finance_scope_id === (int) $organization->id, 404);
        app(InvitationManagementVersion::class)->assertCurrent($invitation, $request->input('version'));
        $service->resend($invitation, $request->user());

        return back()->with('success', __('lang.organization_invitation_resent'));
    }

    public function revoke(Request $request, FinanceScope $organization, FinanceScopeInvitation $invitation, OrganizationInvitationService $service): RedirectResponse
    {
        abort_unless((int) $invitation->finance_scope_id === (int) $organization->id, 404);
        app(InvitationManagementVersion::class)->assertCurrent($invitation, $request->input('version'));
        $service->revoke($invitation, $request->user());

        return back()->with('success', __('lang.organization_invitation_revoked'));
    }
}
