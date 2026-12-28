<?php

namespace App\Http\Controllers\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Services\Auth\PermissionCatalog;
use App\Services\Teams\TeamRolePermissionService;
use App\Services\Teams\TeamScopeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class TeamRoleController extends Controller
{
    public function index(Request $request, FinanceScope $team, PermissionCatalog $catalog, TeamScopeService $teams, TeamRolePermissionService $service): Response
    {
        $actor = $request->user();
        $provider = app(PermissionProvider::class);
        $grantable = array_values(array_filter($teams->assignablePermissionKeys(), fn (string $key): bool => $provider->canInScope($actor, $team, $key)));
        $actorRoles = $provider->roleIdsForUserInScope($actor, $team);
        $groups = collect($catalog->groups())->map(function (array $group) use ($grantable): array {
            $group['permissions'] = array_values(array_filter($group['permissions'], fn (array $item): bool => in_array($item['key'], $grantable, true)));
            if ($group['key'] === 'reports') {
                $group['permissions'] = array_values(array_filter($group['permissions'],
                    fn (array $item): bool => in_array($item['key'], ['reports.view', 'reports.export'], true)));
            }
            return $group;
        })->filter(fn (array $group): bool => $group['permissions'] !== [])->values();
        $roles = Role::query()->where('finance_scope_id', $team->id)->with('permissions')->orderBy('name')->get()
            ->map(function (Role $role) use ($team, $actorRoles, $grantable, $service): array {
                $current = $role->permissions->pluck('name')->sort()->values()->all();
                return ['id' => $role->id, 'name' => $role->name, 'display_name' => $role->display_name,
                    'permissions' => $current, 'version' => $service->version($team, $role),
                    'can_edit' => $team->status === 'active' && $role->name !== 'team-owner'
                        && ! in_array((int) $role->id, $actorRoles, true) && array_diff($current, $grantable) === []];
            });
        return Inertia::render('Teams/Roles', ['team' => $team->only(['id', 'name', 'code', 'status']), 'roles' => $roles, 'permissionGroups' => $groups]);
    }

    public function update(Request $request, FinanceScope $team, Role $role, TeamScopeService $teams, TeamRolePermissionService $service): RedirectResponse
    {
        $data = $request->validate(['permissions' => ['present', 'array'], 'permissions.*' => ['string', 'distinct', Rule::in($teams->assignablePermissionKeys())],
            'version' => ['required', 'string', 'size:64']]);
        $service->update($request->user(), $team, $role, $data['permissions'], $data['version']);
        return back()->with('success', __('lang.role_updated'));
    }
}
