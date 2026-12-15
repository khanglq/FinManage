<?php

namespace App\Queries;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScopeMember;
use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Reports\RollUpReportService;

/** Project classifications follow the same effective mapping and override rules as the Organization roll-up. */
class CommonCategoryReportQuery
{
    private const MODES = ['global_only', 'project_only', 'all_common_classified'];

    public function __construct(
        private readonly RollUpReportService $rollup,
    ) {}

    public function handle(User $user, ?string $mode = null, ?FinanceScope $organization = null): array
    {
        abort_unless($organization && $organization->type === FinanceScopeType::Organization, 404);
        $member = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
            ->where('user_id', $user->id)->where('status', 'active')->exists();
        abort_unless($user->status === 'active' && in_array($organization->status, ['active', 'archived'], true) && $member, 403);
        $mode = in_array($mode, self::MODES, true) ? $mode : 'all_common_classified';
        $source = match ($mode) {
            'global_only' => 'direct',
            'project_only' => 'project',
            default => 'all',
        };
        $report = $this->rollup->handle($organization, $user, ['source' => $source]);
        $rows = collect($report['rows'])->map(function (array $row): array {
            $label = $row['is_unmapped'] ? __('lang.unmapped') : null;
            return [
                'sub_category_id' => $row['target_sub_category_id'],
                'is_unmapped' => $row['is_unmapped'],
                'row_key' => $row['key'],
                'currency' => $row['currency'],
                'category' => $label ?? $row['category'],
                'sub_category' => $label ?? $row['sub_category'],
                'income_total' => $row['income_total'],
                'expense_total' => $row['expense_total'],
                'net_total' => $row['net_total'],
                'transactions_count' => $row['transactions_count'],
                'global_transactions_count' => $row['global_transactions_count'],
                'project_transactions_count' => $row['project_transactions_count'],
                'projects' => collect($row['projects']),
                'transactions' => collect($row['transactions'])->map(fn (array $item): array => [
                    'id' => $item['id'], 'name' => $item['name'], 'type' => $item['type'],
                    'amount' => $item['amount'], 'transaction_date' => $item['transaction_date'],
                    'project' => $item['source_project'],
                ])->values(),
            ];
        })->sortBy(fn (array $row): string => ($row['is_unmapped'] ? 'zzzz' : 'aaaa')
            .'|'.($row['category'] ?? '').'|'.($row['sub_category'] ?? '').'|'.$row['currency'])->values();
        $totalsByCurrency = collect($report['totals_by_currency']);
        if ($report['unknown_currency_count'] > 0) {
            $totalsByCurrency->put('UNKNOWN', [
                'income_total' => null, 'expense_total' => null, 'net_total' => null,
                'transactions_count' => $report['unknown_currency_count'],
            ]);
        }

        return [
            'mode' => $mode,
            'rows' => $rows,
            'totals_by_currency' => $totalsByCurrency,
            'totals' => $report['totals'],
        ];
    }
}
