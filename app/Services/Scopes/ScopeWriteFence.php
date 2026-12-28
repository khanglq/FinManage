<?php

namespace App\Services\Scopes;

use Illuminate\Support\Facades\DB;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Serializes an explicitly scoped write with scope settings changes. */
final class ScopeWriteFence
{
    /** @param list<int> $scopeIds */
    public function run(array $scopeIds, callable $write, ?ConnectionInterface $connection = null, ?callable $didWrite = null, ?callable $authorizeBeforeConflict = null): mixed
    {
        if ($scopeIds === [] || collect($scopeIds)->contains(fn ($id): bool => ! is_int($id) || $id <= 0)) {
            throw new InvalidArgumentException('At least one positive scope ID is required.');
        }
        $ids = array_values(array_unique($scopeIds));
        sort($ids, SORT_NUMERIC);
        $connection ??= DB::connection();

        return $connection->transaction(function () use ($ids, $write, $connection, $didWrite, $authorizeBeforeConflict): mixed {
            if ($connection->getDriverName() === 'sqlite') {
                // SQLite has no row-level FOR UPDATE; acquire its write reservation.
                $connection->table('finance_scopes')->whereIn('id', $ids)->update(['data_revision' => DB::raw('data_revision')]);
            }
            // Individual primary-key lookups prevent MySQL from choosing an index
            // scan for a small IN list and locking unrelated scope rows.
            $changing = false;
            foreach ($ids as $id) {
                $scope = $connection->table('finance_scopes')->where('id', $id)->lockForUpdate()->first(['id', 'active_change_id']);
                if ($scope === null) {
                    throw new InvalidArgumentException('An affected scope no longer exists.');
                }
                if ($scope->active_change_id !== null && $authorizeBeforeConflict === null) {
                    throw new ConflictHttpException(__('lang.scope_change_in_progress'));
                }
                $changing = $changing || $scope->active_change_id !== null;
            }
            if ($authorizeBeforeConflict !== null) $authorizeBeforeConflict();
            if ($changing) throw new ConflictHttpException(__('lang.scope_change_in_progress'));
            $result = $write();
            if ($didWrite === null || $didWrite($result)) {
                foreach ($ids as $id) {
                    $connection->table('finance_scopes')->where('id', $id)->increment('data_revision');
                }
            }

            return $result;
        }, 3);
    }
}
