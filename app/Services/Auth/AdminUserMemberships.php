<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AdminUserMemberships
{
    /** Only shared scopes in which the viewing administrator is an active member are disclosed. */
    public function forViewer(User $viewer, array $userIds): array
    {
        if ($userIds === []) return [];
        $visible = DB::table('finance_scope_members as viewer')
            ->join('finance_scopes as scope', 'scope.id', '=', 'viewer.finance_scope_id')
            ->where('viewer.user_id', $viewer->id)->where('viewer.status', 'active')
            ->whereIn('scope.type', ['organization', 'project', 'team'])->whereNull('scope.deleted_at')
            ->select('scope.id', 'scope.type', 'scope.name', 'scope.code', 'scope.status', 'scope.owner_user_id')->get();
        $assigned = DB::table('model_has_roles')->where('model_type', $viewer->getMorphClass())->where('model_id', $viewer->id)
            ->whereIn('finance_scope_id', $visible->pluck('id'))->pluck('finance_scope_id')->map(fn ($id) => (int) $id)->all();
        $orgBypass = app(\App\Contracts\Auth\PermissionProvider::class)->canInSystem($viewer, 'projects.view');
        $visible = $visible->filter(fn ($scope) => $scope->type === 'team' || in_array((int) $scope->id, $assigned, true)
            || ($scope->type === 'organization' && ($orgBypass || (int) $scope->owner_user_id === (int) $viewer->id)))->keyBy('id');
        if ($visible->isEmpty()) return [];
        $scopeIds = $visible->keys()->all();
        $memberships = DB::table('finance_scope_members')->whereIn('finance_scope_id', $scopeIds)
            ->whereIn('user_id', $userIds)->orderBy('finance_scope_id')->get(['finance_scope_id', 'user_id', 'status']);
        $roles = DB::table('model_has_roles as assignment')->join('roles as role', 'role.id', '=', 'assignment.role_id')
            ->where('assignment.model_type', (new User)->getMorphClass())->whereIn('assignment.model_id', $userIds)
            ->whereIn('assignment.finance_scope_id', $scopeIds)->whereColumn('role.finance_scope_id', 'assignment.finance_scope_id')
            ->orderBy('role.name')->get(['assignment.finance_scope_id', 'assignment.model_id', 'role.id', 'role.name', 'role.display_name'])
            ->groupBy(fn ($row) => $row->finance_scope_id.':'.$row->model_id);
        $result = [];
        foreach ($memberships as $membership) {
            $scope = $visible[$membership->finance_scope_id];
            $key = $membership->finance_scope_id.':'.$membership->user_id;
            $result[(int) $membership->user_id][] = [
                'scope_id' => (int) $scope->id, 'type' => $scope->type, 'name' => $scope->name, 'code' => $scope->code,
                'scope_status' => $scope->status, 'membership_status' => $membership->status,
                'roles' => ($roles->get($key) ?? collect())->map(fn ($role) => [
                    'id' => (int) $role->id, 'name' => $role->name, 'display_name' => $role->display_name,
                ])->values()->all(),
            ];
        }
        return $result;
    }
}
