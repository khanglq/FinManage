<?php

namespace App\Http\Controllers\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\StoreProjectMemberRequest;
use App\Http\Requests\Projects\UpdateProjectMemberRequest;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use App\Services\Projects\ProjectInvitationService;
use App\Services\Projects\ProjectMemberAccessGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProjectMemberController extends Controller
{
    public function __construct(
        private readonly RolePermissionService $rolePermissionService,
        private readonly ProjectInvitationService $projectInvitationService,
        private readonly PermissionProvider $permissions,
    ) {}

    public function index(Project $project): Response
    {
        $memberIds = FinanceScopeMember::query()->where('finance_scope_id', $project->finance_scope_id)
            ->where('status', 'active')
            ->whereIn('user_id', $this->permissions->userIdsForScope($this->projectScope($project)))
            ->pluck('user_id')->all();
        $roles = Role::query()
            ->where('finance_scope_id', $project->finance_scope_id)
            ->with('permissions')
            ->orderBy('display_name')
            ->get();

        return Inertia::render('Projects/Members', [
            'project' => $this->projectPayload($project),
            'roles' => $roles
                ->map(fn (Role $role): array => $this->roleOptionPayload($role))
                ->values(),
            'members' => User::query()
                ->whereIn('id', $memberIds)
                ->with(['roles' => fn ($roles) => $roles
                    ->wherePivot('finance_scope_id', $project->finance_scope_id)
                    ->where('roles.finance_scope_id', $project->finance_scope_id)
                    ->with('permissions')
                    ->orderBy('display_name')])
                ->orderBy('name')
                ->get()
                ->map(fn (User $member): array => $this->memberPayload($member))
                ->values(),
            'invitations' => FinanceScopeInvitation::query()
                ->where('finance_scope_id', $project->finance_scope_id)
                ->with('role:id,name,display_name')
                ->latest()
                ->get()
                ->map(fn (FinanceScopeInvitation $invitation): array => [
                    'id' => $invitation->id,
                    'email' => $invitation->email,
                    'role_id' => $invitation->role_id,
                    'role_name' => $invitation->role?->display_name ?? $invitation->role_key,
                    'role_key' => $invitation->role?->name ?? $invitation->role_key,
                    'status' => $invitation->status,
                    'management_version' => $invitation->managementVersion(),
                    'expires_at' => $invitation->expires_at?->toISOString(),
                    'created_at' => $invitation->created_at?->toISOString(),
                ])
                ->values(),
        ]);
    }

    public function store(StoreProjectMemberRequest $request, Project $project): RedirectResponse
    {
        $data = $request->validated();
        $role = $this->projectRole($project, (int) $data['role_id']);

        $this->projectInvitationService->invite(
            $project,
            $data['email'],
            $role,
            $request->user(),
        );

        return back()->with('success', __('lang.project_member_invitation_sent'));
    }

    public function update(UpdateProjectMemberRequest $request, Project $project, User $member): RedirectResponse
    {
        DB::transaction(function () use ($request, $project, $member): void {
            $guard = app(ProjectMemberAccessGuard::class);
            [$project, $scope] = $guard->lock($request->user(), $project);
            $this->authorizeProjectMember($project, $member);
            $role = Role::query()->where('project_id', $project->id)->where('finance_scope_id', $scope->id)
                ->lockForUpdate()->findOrFail((int) $request->validated('role_id'));
            if ((int) $scope->owner_user_id === (int) $member->id && ! $this->rolePermissionService->roleHasProjectManagementPermission($role)) {
                throw ValidationException::withMessages(['role_id' => __('lang.project_owner_manage_required')]);
            }
            $guard->assertRoleDelegable($request->user(), $project, $role);
            $this->assertMemberManagerWouldRemain($project, $member, $role);
            $this->replaceProjectMemberRole($project, $member, $role);
        });

        return back()->with('success', __('lang.project_member_updated'));
    }

    public function destroy(Request $request, Project $project, User $member): RedirectResponse
    {
        DB::transaction(function () use ($request, $project, $member): void {
            [$project, $scope] = app(ProjectMemberAccessGuard::class)->lock($request->user(), $project);
            abort_if((int) $scope->owner_user_id === (int) $member->id, 422, __('lang.project_owner_cannot_remove'));
            $this->authorizeProjectMember($project, $member);
            $this->assertMemberManagerWouldRemain($project, $member);
            FinanceScopeMember::query()->where('finance_scope_id', $scope->id)->where('user_id', $member->id)
                ->where('status', 'active')->update(['status' => 'removed', 'removed_at' => now()]);
            $this->deleteProjectMemberRoles($project, $member);
        });

        return back()->with('success', __('lang.project_member_removed'));
    }

    private function authorizeProjectMember(Project $project, User $member): void
    {
        abort_unless($this->projectMemberExists($project, $member), 404);
    }

    private function projectMemberExists(Project $project, User $member): bool
    {
        return FinanceScopeMember::query()->where('finance_scope_id', $project->finance_scope_id)
            ->where('user_id', $member->id)->where('status', 'active')->lockForUpdate()->exists()
            && $this->permissions->hasRoleAssignment($member, $this->projectScope($project));
    }

    private function projectRole(Project $project, int $roleId): Role
    {
        return Role::query()
            ->where('finance_scope_id', $project->finance_scope_id)
            ->whereKey($roleId)
            ->firstOrFail();
    }

    private function replaceProjectMemberRole(Project $project, User $member, Role $role): void
    {
        $this->permissions->replaceRole($member, $this->projectScope($project), $role->id);
    }

    private function deleteProjectMemberRoles(Project $project, User $member): void
    {
        $this->permissions->removeRoles($member, $this->projectScope($project));
    }

    private function assertMemberManagerWouldRemain(Project $project, User $member, ?Role $nextRole = null): void
    {
        if (! $this->memberHasProjectManagementPermission($project, $member)) {
            return;
        }

        if ($nextRole && $this->rolePermissionService->roleHasProjectManagementPermission($nextRole)) {
            return;
        }

        if ($this->rolePermissionService->anotherActiveProjectManagerExists($project, excludingUser: $member)) {
            return;
        }

        throw ValidationException::withMessages(['member' => __('lang.project_last_manager_blocked')]);
    }

    private function memberHasProjectManagementPermission(Project $project, User $member): bool
    {
        $roleIds = $this->permissions->roleIdsForUserInScope($member, $this->projectScope($project));

        if ($roleIds === []) {
            return false;
        }

        return DB::table('roles')
            ->join('role_has_permissions', 'role_has_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('roles.finance_scope_id', $project->finance_scope_id)
            ->whereIn('roles.id', $roleIds)
            ->whereIn('permissions.name', ['projects.members.manage', 'projects.roles.manage'])
            ->exists();
    }

    private function projectScope(Project $project): FinanceScope
    {
        return $project->financeScope()->firstOrFail();
    }

    private function projectPayload(Project $project): array
    {
        return [
            'id' => $project->id,
            'name' => $project->name,
            'code' => $project->code,
            'status' => $project->status,
        ];
    }

    private function roleOptionPayload(Role $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'display_name' => $role->display_name,
            'description' => $role->description,
            'permissions_count' => $role->permissions->count(),
            'is_project_manager' => $this->rolePermissionService->roleHasProjectManagementPermission($role),
        ];
    }

    private function memberPayload(User $member): array
    {
        $roles = $member->roles
            ->map(fn (Role $role): array => $this->roleOptionPayload($role))
            ->values();

        return [
            'id' => $member->id,
            'name' => $member->name,
            'email' => $member->email,
            'status' => $member->status,
            'role_id' => $roles->first()['id'] ?? null,
            'roles' => $roles,
            'is_project_manager' => $roles->contains(fn (array $role): bool => $role['is_project_manager']),
        ];
    }
}
