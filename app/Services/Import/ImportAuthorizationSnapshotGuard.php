<?php

namespace App\Services\Import;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Compare the transaction snapshot to locked, current authorization rows. */
final class ImportAuthorizationSnapshotGuard
{
    /** @return list<object> */
    public function lockAndVerify(User $actor, int $scopeId, string $errorField = 'batch'): array
    {
        $this->errorField = $errorField;
        $assignments = app(\App\Infrastructure\Auth\SpatiePermissionAssignments::class);
        $roles = $this->sameRows(fn () => $assignments->rolesForSnapshot($actor, $scopeId));
        $roleIds = array_values(array_unique(array_map(fn ($row): int => (int) $row->role_id, $roles)));
        sort($roleIds);

        $this->sameRows(fn () => $assignments->directPermissionsForSnapshot($actor, $scopeId));
        $this->sameRows(fn () => DB::table('roles')->whereIn('id', $roleIds)->orderBy('id'));
        $this->sameRows(fn () => DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->orderBy('role_id')->orderBy('permission_id'));
        $grants = $this->sameRows(fn () => DB::table('role_category_permissions')->whereIn('role_id', $roleIds)->orderBy('id'));
        $this->sameRows(fn () => DB::table('finance_scope_members')->where('finance_scope_id', $scopeId)
            ->where('user_id', $actor->id)->orderBy('id'));
        $this->sameRows(fn () => DB::table('users')->where('id', $actor->id));
        $scopes = $this->sameRows(fn () => DB::table('finance_scopes')->where('id', $scopeId));
        $parentId = $scopes[0]->parent_scope_id ?? null;
        if ($parentId !== null) {
            $this->sameRows(fn () => DB::table('finance_scopes')->where('id', $parentId), shared: true);
        }
        $this->sameRows(fn () => DB::table('projects')->where('finance_scope_id', $scopeId)->orderBy('id'));

        return $grants;
    }

    private string $errorField = 'batch';

    /** @param list<int> $accountIds @param list<int> $leafIds @param list<object> $grants */
    public function lockMasters(array $accountIds, array $leafIds, array $grants): void
    {
        $this->sameRows(fn () => DB::table('accounts')->whereIn('id', $accountIds)->orderBy('id'));
        foreach ($grants as $grant) {
            if ($grant->sub_category_id) {
                $leafIds[] = (int) $grant->sub_category_id;
            }
        }
        $leafIds = array_values(array_unique($leafIds));
        sort($leafIds);
        $leaves = $this->sameRows(fn () => DB::table('sub_categories')->whereIn('id', $leafIds)->orderBy('id'));
        $categoryIds = array_values(array_unique(array_map(fn ($row): int => (int) $row->category_id, $leaves)));
        foreach ($grants as $grant) {
            if ($grant->category_id) {
                $categoryIds[] = (int) $grant->category_id;
            }
        }
        $categoryIds = array_values(array_unique($categoryIds));
        sort($categoryIds);
        $this->sameRows(fn () => DB::table('categories')->whereIn('id', $categoryIds)->orderBy('id'));
    }

    /** @return list<object> */
    private function sameRows(callable $query, bool $shared = false): array
    {
        /** @var Builder $snapshotQuery */
        $snapshotQuery = $query();
        $snapshot = $snapshotQuery->get()->all();
        $lockingQuery = $query();
        $locked = ($shared ? $lockingQuery->sharedLock() : $lockingQuery->lockForUpdate())->get()->all();
        if (json_encode($snapshot, JSON_THROW_ON_ERROR) !== json_encode($locked, JSON_THROW_ON_ERROR)) {
            throw ValidationException::withMessages([
                $this->errorField => $this->errorField === 'batch' ? __('lang.import_not_ready') : __('lang.sub_category_out_of_scope'),
            ]);
        }

        return $locked;
    }
}
