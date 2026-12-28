<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use App\Contracts\Auth\PermissionProvider;
use App\Services\Auth\PermissionScopeContext;
use App\Services\Auth\AdminUserMemberships;
use App\Services\Auth\SystemUserManagerGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $users = User::query()->with('roles')->orderBy('name')->get();
        $memberships = app(AdminUserMemberships::class)->forViewer($request->user(), $users->modelKeys());
        return Inertia::render('Settings/Users', [
            'users' => $users->map(function (User $user) use ($memberships): array {
                $roles = $user->roles->map(fn (Role $role) => $role->only(['id', 'name', 'display_name']))->values()->all();
                return [...$user->only(['id', 'name', 'email', 'phone', 'status']), 'roles' => $roles,
                    'system_roles' => $roles, 'workspace_memberships' => $memberships[(int) $user->id] ?? []];
            }),
            'roles' => Role::query()->whereNull('finance_scope_id')->whereNull('project_id')->where('guard_name', 'web')
                ->with('permissions')->orderBy('name')->get()->map(fn (Role $role) => [
                    'id' => $role->id, 'name' => $role->name, 'display_name' => $role->display_name,
                    'can_assign' => $role->permissions->every(fn ($permission) => app(PermissionProvider::class)->canInSystem($request->user(), $permission->name)),
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        $roles = $data['roles'] ?? [];
        unset($data['roles']);

        DB::transaction(function () use ($request, $data, $roles): void {
            $guard = app(SystemUserManagerGuard::class);
            $guard->lock();
            $guard->assertDelegable($request->user(), $roles);
            $user = User::create($data);
            app(PermissionScopeContext::class)->runSystem(fn () => $user->syncRoles($roles));
        });

        return back()->with('success', __('lang.user_created'));
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $this->validatedData($request, $user);
        $roles = $data['roles'] ?? null;
        unset($data['roles']);

        if (! $request->filled('password')) {
            unset($data['password']);
        }

        DB::transaction(function () use ($request, $user, $data, $roles): void {
            $guard = app(SystemUserManagerGuard::class);
            $guard->lock();
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $guard->assertManagersRemain($user, $data['status'], $roles);
            if ($roles !== null) {
                $current = app(PermissionProvider::class)->roleIdsForUserInSystem($user);
                $guard->assertDelegable($request->user(), $roles, $current);
            }
            $user->update($data);
            if ($roles !== null) app(PermissionScopeContext::class)->runSystem(fn () => $user->syncRoles($roles));
        });

        return back()->with('success', __('lang.user_updated'));
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_if($user->is($request->user()), 422, __('lang.cannot_delete_current_user'));

        DB::transaction(function () use ($user): void {
            $guard = app(SystemUserManagerGuard::class);
            $guard->lock();
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $guard->assertManagersRemain($user, 'inactive', null);
            $user->delete();
        });

        return back()->with('success', __('lang.user_deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request, ?User $user = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user?->id)],
            'phone' => ['nullable', 'string', 'max:32'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'password' => [$user ? 'nullable' : 'required', 'string', 'min:8'],
            'roles' => ['array'],
            'roles.*' => ['integer', 'distinct', Rule::exists('roles', 'id')->whereNull('finance_scope_id')->whereNull('project_id')->where('guard_name', 'web')],
        ]);
    }
}
