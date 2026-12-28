<?php

namespace App\Infrastructure\Auth;

use Illuminate\Support\Facades\DB;
use LogicException;

/** Keep the category tree stable and reject a stale repeatable-read snapshot. */
final class CategoryScopeSnapshotLock
{
    public function matches(int $scopeId): bool
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Category trees can only be locked inside a transaction.');
        }

        foreach ([
            'categories' => ['id', 'finance_scope_id', 'deleted_at'],
            'sub_categories' => ['id', 'finance_scope_id', 'category_id', 'parent_id', 'path', 'deleted_at'],
        ] as $table => $columns) {
            $query = DB::table($table)->where('finance_scope_id', $scopeId)->orderBy('id');
            $current = (clone $query)->lockForUpdate()->get($columns)->map(fn ($row): array => (array) $row)->all();
            $snapshot = (clone $query)->get($columns)->map(fn ($row): array => (array) $row)->all();
            if ($current !== $snapshot) {
                return false;
            }
        }

        return true;
    }
}
