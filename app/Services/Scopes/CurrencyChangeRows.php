<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** The monetary rows the publisher must account for, including archived rows. */
final class CurrencyChangeRows
{
    public const TABLES = [
        'accounts', 'transactions', 'budgets', 'goals', 'goal_progress_history',
        'team_contributions', 'team_transaction_splits', 'team_settlement_batches',
        'team_member_settlements', 'team_settlement_payments', 'settlement_adjustments',
    ];

    public function query(FinanceScope $scope, string $table): Builder
    {
        if (! in_array($table, self::TABLES, true)) throw new InvalidArgumentException('Unknown currency source table.');

        return match ($table) {
            'goal_progress_history' => DB::table($table)->whereIn('goal_id',
                DB::table('goals')->where('finance_scope_id', $scope->id)->select('id')),
            'settlement_adjustments' => DB::table($table)->whereIn('team_member_settlement_id',
                DB::table('team_member_settlements')->where('finance_scope_id', $scope->id)->select('id')),
            default => DB::table($table)->where('finance_scope_id', $scope->id),
        };
    }
}
