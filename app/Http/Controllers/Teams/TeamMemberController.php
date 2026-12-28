<?php

namespace App\Http\Controllers\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Teams\TeamInvitationAccessGuard;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamMemberRoleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TeamMemberController extends Controller
{
    public function __construct(private readonly TeamScopeService $teamScopeService) {}

    public function index(Request $request, FinanceScope $team): Response
    {
        $actor = $request->user();
        $provider = app(PermissionProvider::class);
        $roles = Role::query()->where('finance_scope_id', $team->id)->where('guard_name', 'web')->orderBy('id')->get();
        $assignableIds = DB::transaction(function () use ($actor, $team, $roles): array {
            $guard = app(TeamInvitationAccessGuard::class);
            return $roles->filter(function (Role $role) use ($guard, $actor, $team): bool {
                try {
                    $guard->assertRoleDelegable($actor, $team, $role);
                    return true;
                } catch (ValidationException) {
                    return false;
                }
            })->pluck('id')->map(fn ($id): int => (int) $id)->all();
        });
        $rolePayload = fn (Role $role): array => ['id' => $role->id, 'name' => $role->name, 'display_name' => $role->display_name];
        return Inertia::render('Teams/Members', [
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'code' => $team->code,
                'owner_user_id' => $team->owner_user_id,
            ],
            'members' => FinanceScopeMember::query()
                ->where('finance_scope_id', $team->id)
                ->with('user:id,name,email,status')
                ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
                ->orderBy('joined_at')
                ->get()
                ->map(function (FinanceScopeMember $membership) use ($team, $actor, $provider, $roles, $rolePayload, $assignableIds): array {
                    $assigned = $membership->user ? $provider->roleIdsForUserInScope($membership->user, $team) : [];
                    $editable = array_values(array_intersect($assigned, $assignableIds));
                    return [
                    'id' => $membership->id,
                    'user_id' => $membership->user_id,
                    'name' => $membership->user?->name,
                    'email' => $membership->user?->email,
                    'user_status' => $membership->user?->status,
                    'status' => $membership->status,
                    'joined_at' => $membership->joined_at?->toISOString(),
                    'removed_at' => $membership->removed_at?->toISOString(),
                    'is_owner' => (int) $team->owner_user_id === (int) $membership->user_id,
                    'roles' => $roles->whereIn('id', $assigned)->values()->map($rolePayload),
                    'editable_role_ids' => $editable,
                    'role_version' => app(TeamMemberRoleService::class)->version($team, $membership),
                    'can_edit_role' => $team->status === 'active' && $membership->status === 'active'
                        && $membership->user?->status === 'active' && (int) $membership->user_id !== (int) $team->owner_user_id
                        && (int) $membership->user_id !== (int) $actor->id && $editable !== [],
                    ];
                })->values(),
            'assignable_roles' => $roles->whereIn('id', $assignableIds)->values()->map($rolePayload),
            'invitations' => FinanceScopeInvitation::query()
                ->where('finance_scope_id', $team->id)
                ->latest()
                ->get()
                ->map(fn (FinanceScopeInvitation $invitation): array => [
                    'id' => $invitation->id,
                    'email' => $invitation->email,
                    'role_key' => $invitation->role_key,
                    'status' => $invitation->status,
                    'management_version' => $invitation->managementVersion(),
                    'expires_at' => $invitation->expires_at?->toISOString(),
                    'created_at' => $invitation->created_at?->toISOString(),
                ])->values(),
            'can_manage_invitations' => $team->status === 'active' && $request->user()->can('teams.invitations.manage'),
        ]);
    }

    public function destroy(Request $request, FinanceScope $team, User $member): RedirectResponse
    {
        abort_if((int) $team->owner_user_id === (int) $member->id, 422, __('lang.team_owner_cannot_remove'));

        $membershipExists = FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('user_id', $member->id)
            ->where('status', 'active')
            ->exists();

        abort_unless($membershipExists, 404);

        $this->teamScopeService->removeMember($team, $member, $request->user());

        return back()->with('success', __('lang.team_member_removed'));
    }

    public function updateRole(Request $request, FinanceScope $team, User $member): RedirectResponse
    {
        $data = $request->validate([
            'old_role_id' => ['required', 'integer', 'min:1'],
            'new_role_id' => ['required', 'integer', 'min:1', 'different:old_role_id'],
            'version' => ['required', 'string', 'max:128'],
        ]);
        app(TeamMemberRoleService::class)->change($request->user(), $team, $member,
            (int) $data['old_role_id'], (int) $data['new_role_id'], $data['version']);

        return back()->with('success', __('lang.role_updated'));
    }
}
