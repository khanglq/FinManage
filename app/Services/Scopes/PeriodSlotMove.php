<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Atomic internal primitive; caller still validates the destination and writes its audit. */
final class PeriodSlotMove
{
    /** @param list<int> $ids */
    public function run(FinanceScope $scope, string $table, array $ids, callable $change, bool $revisionAtPublish = false): mixed
    {
        if ($revisionAtPublish && DB::transactionLevel() === 0) {
            throw new \LogicException('Deferred revision requires an enclosing publishing transaction.');
        }
        $definition = match ($table) {
            'budgets' => ['budgets_period_scope_key_unique', 'budgets_scope_category_month_slot_unique',
                ['finance_scope_id', 'category_bucket', 'period_month', 'period_slot']],
            'team_settlement_batches' => ['team_settlement_batches_scope_period_unique', 'team_batches_scope_period_slot_unique',
                ['finance_scope_id', 'period_start', 'period_end', 'period_slot']],
            default => throw new InvalidArgumentException('Unsupported period table.'),
        };
        if ($ids === [] || count($ids) !== count(array_unique($ids))
            || collect($ids)->contains(fn ($id): bool => ! is_int($id) || $id <= 0)) {
            throw new InvalidArgumentException('Period IDs must be distinct positive integers.');
        }
        sort($ids, SORT_NUMERIC);

        return app(ScopeWriteFence::class)->run([(int) $scope->id], function () use ($scope, $table, $ids, $change, $definition): mixed {
            $indexes = collect(Schema::getIndexes($table));
            if ($indexes->contains(fn (array $index): bool => $index['name'] === $definition[0])
                || ! $indexes->contains(fn (array $index): bool => $index['name'] === $definition[1]
                    && $index['unique'] && $index['columns'] === $definition[2])) {
                throw new ConflictHttpException(__('lang.scope_change_internal_unsupported'));
            }
            if (DB::table($table)->where('finance_scope_id', $scope->id)->where('period_slot', '<>', 0)->exists()) {
                throw new ConflictHttpException(__('lang.scope_change_in_progress'));
            }
            foreach ($ids as $id) {
                $row = DB::table($table)->where('finance_scope_id', $scope->id)->where('id', $id)->lockForUpdate()->first(['id', 'period_slot']);
                if (! $row || (int) $row->period_slot !== 0) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                DB::table($table)->where('id', $id)->where('finance_scope_id', $scope->id)->where('period_slot', 0)->update(['period_slot' => $id]);
            }
            $result = $change();
            foreach ($ids as $id) {
                $updated = DB::table($table)->where('id', $id)->where('finance_scope_id', $scope->id)
                    ->where('period_slot', $id)->update(['period_slot' => 0]);
                if ($updated !== 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }

            return $result;
        }, didWrite: static fn (): bool => ! $revisionAtPublish);
    }
}
