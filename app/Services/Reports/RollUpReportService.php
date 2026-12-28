<?php

namespace App\Services\Reports;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Infrastructure\Auth\CategoryScopeSnapshotLock;
use App\Models\FinanceCategoryMapping;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class RollUpReportService
{
    public function __construct(
        private readonly CategoryScopeService $categoryScopeService,
        private readonly PermissionProvider $permissions,
    ) {}

    /**
     * @param  array{date_from?: string|null, date_to?: string|null}  $filters
     * @return array{
     *     target_scope: array<string, mixed>,
     *     filters: array<string, string|null>,
     *     rows: array<int, array<string, mixed>>,
     *     totals: array<string, string|int>
     * }
     */
    public function handle(FinanceScope $organization, User $actor, array $filters = []): array
    {
        // Keep the transaction and its separately loaded time anchor in the same
        // consistent snapshot while current authorization is revalidated below.
        return DB::transaction(function () use ($organization, $actor, $filters): array {
            // Route binding may have happened before a timezone change committed.
            // Read the scope itself in the same snapshot as mappings and anchors.
            $current = FinanceScope::query()->findOrFail($organization->id);

            return $this->handleSnapshot($current, $actor, $filters);
        });
    }

    private function handleSnapshot(FinanceScope $organization, User $actor, array $filters): array
    {
        if ($organization->active_change_id !== null) {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(__('lang.scope_change_in_progress'));
        }
        $dates = $this->normalizeFilters($filters);
        $source = $filters['source'] ?? 'all';
        if (! in_array($source, ['all', 'direct', 'project'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['source' => __('validation.in', ['attribute' => 'source'])]);
        }
        $canViewOrganizationRollup = $this->canViewOrganizationRollup($actor, $organization);
        $resolvedTransactions = $source === 'project' ? collect()
            : $this->resolvedDirectTransactions($organization, $actor, $dates, $canViewOrganizationRollup);

        if ($source !== 'direct') {
            foreach ($this->reportableChildProjects($organization, $actor) as $project) {
                $projectScope = $project->financeScope;
                if ($projectScope?->active_change_id !== null) {
                    // Do not disclose the state of a Project whose access was revoked
                    // after the consistent snapshot was established.
                    $member = FinanceScopeMember::query()->where('finance_scope_id', $projectScope->id)
                        ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
                    if (! $member || ! app(ScopedPermissionReadLock::class)->allows($actor, $projectScope, 'reports.categories.view')) continue;
                    throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(__('lang.scope_change_in_progress'));
                }
                $resolvedTransactions = $resolvedTransactions->merge(
                    $this->resolvedProjectTransactions($organization, $actor, $project, $dates),
                );
            }
        }

        $resolvedTransactions = $resolvedTransactions
            ->unique('id')
            ->when($dates['type'], fn (Collection $items, string $type): Collection => $items->where('type', $type))
            ->when($dates['currency'], fn (Collection $items, string $currency): Collection => $items->where('currency', $currency))
            ->values();
        $resolvedTransactions = $this->revalidateProjectTransactions($organization, $actor, $resolvedTransactions);
        $rows = $this->rows($resolvedTransactions);
        $known = $resolvedTransactions->where('currency', '!=', 'UNKNOWN');
        $groups = $known->groupBy('currency');
        if ($resolvedTransactions->isEmpty() && $dates['currency'] !== 'UNKNOWN') {
            $emptyCurrency = $dates['currency'] ?? $organization->currency_code;
            if (is_string($emptyCurrency) && preg_match('/^[A-Z]{3}$/', $emptyCurrency)) {
                $groups->put($emptyCurrency, collect());
            }
        }
        $totalsByCurrency = $groups->sortKeys()->map(function (Collection $items): array {
            $income = $this->sumAmounts($items->where('type', TransactionType::Income->value)->pluck('amount'));
            $expense = $this->sumAmounts($items->where('type', TransactionType::Expense->value)->pluck('amount'));

            return [
                'income_total' => $this->formatMoney($income),
                'expense_total' => $this->formatMoney($expense),
                'net_total' => $this->formatMoney($income->minus($expense)),
                'transactions_count' => $items->count(),
                'unmapped_transactions_count' => $items->where('resolution', 'unmapped')->count(),
            ];
        })->all();
        $unknownCount = $resolvedTransactions->count() - $known->count();
        $singleTotal = $unknownCount === 0 && count($totalsByCurrency) === 1 ? reset($totalsByCurrency) : null;

        return [
            'target_scope' => [
                'id' => $organization->id,
                'name' => $organization->name,
                'code' => $organization->code,
            ],
            'filters' => $dates,
            'rows' => $rows->values()->all(),
            'totals_by_currency' => $totalsByCurrency,
            'unknown_currency_count' => $unknownCount,
            'totals' => [
                'income_total' => $singleTotal['income_total'] ?? null,
                'expense_total' => $singleTotal['expense_total'] ?? null,
                'net_total' => $singleTotal['net_total'] ?? null,
                'transactions_count' => $resolvedTransactions->count(),
                'unmapped_transactions_count' => $resolvedTransactions
                    ->where('resolution', 'unmapped')
                    ->count(),
            ],
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function resolvedDirectTransactions(FinanceScope $organization, User $actor, array $dates, bool $canViewAll): Collection
    {
        $context = FinanceContext::organization($organization);
        $query = Transaction::query()->forFinanceScope($organization)->whereNull('project_id')
            ->where('status', 'settled')
            ->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->when($dates['date_from'], fn (Builder $q, string $date): Builder => $q->whereDate('transaction_date', '>=', $date))
            ->when($dates['date_to'], fn (Builder $q, string $date): Builder => $q->whereDate('transaction_date', '<=', $date));
        if (! $canViewAll) {
            $this->categoryScopeService->includingArchived()->applyToTransactions($query, $actor, $context);
        }
        $transactions = $query->with('subCategory.category')->orderBy('transaction_date')->orderBy('id')->get();
        $isScopedViewer = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
            ->where('user_id', $actor->id)->where('status', 'active')->exists()
            && $this->permissions->canInScope($actor, $organization, 'transactions.view');
        $visibleIds = $isScopedViewer
            ? $this->categoryScopeService->includingArchived()->applyToTransactions(
                Transaction::query()->whereIn('id', $transactions->pluck('id')), $actor, $context,
            )->pluck('id')->all()
            : [];

        return $transactions->toBase()->map(function (Transaction $transaction) use ($organization, $visibleIds): array {
            $category = $transaction->subCategory;
            $target = $category && (int) $category->finance_scope_id === (int) $organization->id ? $category : null;

            return [
                ...$this->transactionRow($transaction, $category, $target, 'direct'),
                '_can_view_detail' => in_array($transaction->id, $visibleIds, true),
            ];
        });
    }

    /**
     * @param  array{date_from: string|null, date_to: string|null}  $dates
     * @return Collection<int, array<string, mixed>>
     */
    private function resolvedProjectTransactions(
        FinanceScope $organization,
        User $actor,
        Project $project,
        array $dates,
    ): Collection {
        $intervals = null;
        if ($dates['date_from'] || $dates['date_to']) {
            try {
                $intervals = \App\Services\Scopes\ScopeDateRange::utcIntervals($dates['date_from'], $dates['date_to'], (string) $organization->business_timezone);
            } catch (\InvalidArgumentException) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'date_from' => __('lang.business_timezone_unknown'),
                ]);
            }
        }
        $transactions = Transaction::query()
            ->forProject($project)
            ->where('status', 'settled')
            ->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->tap(fn (Builder $query): Builder => $this->categoryScopeService
                ->includingArchived()->applyToTransactions($query, $actor, FinanceContext::project($project)))
            ->when($intervals !== null, fn (Builder $query): Builder => $query->where(function (Builder $query) use ($intervals): void {
                $query->whereHas('transactionDateAnchor', function (Builder $anchor) use ($intervals): void {
                    \App\Services\Scopes\ScopeDateRange::applyIntervals($anchor, 'instant_utc', $intervals);
                })->orWhereDoesntHave('transactionDateAnchor');
            }))
            ->with([
                'project',
                'account',
                'subCategory.category',
                'transactionDateAnchor',
                'categoryOverrides' => fn ($query) => $query
                    ->where('target_scope_id', $organization->id)
                    ->with('targetSubCategory.category'),
            ])
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();

        $canViewDetails = $project->financeScope
            && FinanceScopeMember::query()->where('finance_scope_id', $project->finance_scope_id)
                ->where('user_id', $actor->id)->where('status', 'active')->exists()
            && $this->permissions->canInScope($actor, $project->financeScope, 'transactions.view');
        $visibleIds = $canViewDetails
            ? $this->categoryScopeService->includingArchived()->applyToTransactions(
                Transaction::query()->whereIn('id', $transactions->pluck('id')),
                $actor,
                FinanceContext::project($project),
            )->pluck('id')->all()
            : [];

        return $transactions->map(function (Transaction $transaction) use ($organization, $project, $visibleIds, $dates): ?array {
            $date = $this->projectedOrganizationDate($transaction, $project, $organization);
            if (($dates['date_from'] && $date < $dates['date_from']) || ($dates['date_to'] && $date > $dates['date_to'])) {
                return null;
            }
            return [
                ...$this->resolveTransaction($transaction, $organization, $date),
                'source_project' => ['id' => $project->id, 'name' => $project->name, 'code' => $project->code],
                '_can_view_detail' => in_array($transaction->id, $visibleIds, true),
            ];
        })->filter()->values();
    }

    private function projectedOrganizationDate(Transaction $transaction, Project $project, FinanceScope $organization): string
    {
        try {
            if (! is_string($organization->business_timezone)
                || ! in_array($organization->business_timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
                throw new \InvalidArgumentException('Unknown organization timezone.');
            }
            $anchor = $transaction->transactionDateAnchor;
            if ($anchor) {
                abort_unless((int) $anchor->scope_id === (int) $transaction->finance_scope_id, 409);
                $instant = CarbonImmutable::parse($anchor->instant_utc, 'UTC');
            } else {
                $date = $transaction->transaction_date?->toDateString();
                $source = $project->financeScope;
                if (! $date || ! $source || ! app(\App\Services\Scopes\BusinessTimezone::class)->hasVerifiedLegacySource($source)) {
                    throw new \InvalidArgumentException('Missing anchor or source timezone.');
                }
                $instant = CarbonImmutable::instance(\App\Services\Scopes\LocalDateAnchor::fromDate(
                    $date, $source->business_timezone,
                )->utc());
            }
            return $instant->setTimezone($organization->business_timezone)->toDateString();
        } catch (\InvalidArgumentException) {
            abort(409, __('lang.business_timezone_unknown'));
        }
    }

    /**
     * @return Collection<int, Project>
     */
    private function reportableChildProjects(FinanceScope $organization, User $actor): Collection
    {
        $query = Project::query()
            ->whereHas('financeScope', fn (Builder $scope): Builder => $scope
                ->where('parent_scope_id', $organization->id))
            ->orderBy('name');

        return $query
            ->whereIn('id', $this->projectIdsWithPermission($organization, $actor, 'reports.categories.view'))
            ->get();
    }

    /** @param Collection<int, array<string, mixed>> $transactions */
    private function revalidateProjectTransactions(FinanceScope $organization, User $actor, Collection $transactions): Collection
    {
        $projectRows = $transactions->whereNotNull('source_project');
        if ($projectRows->isEmpty()) {
            return $transactions;
        }

        $authorizedDetails = DB::transaction(function () use ($organization, $actor, $projectRows): array {
            $details = [];
            $permissionLock = app(ScopedPermissionReadLock::class);

            foreach ($this->reportableChildProjects($organization, $actor) as $project) {
                $ids = $projectRows->where('source_project.id', $project->id)->pluck('id')->all();
                $scope = $project->financeScope;
                if ($ids === [] || ! $scope) {
                    continue;
                }

                $member = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                    ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
                if (! $member || ! $permissionLock->allows($actor, $scope, 'reports.categories.view')) {
                    continue;
                }

                // MySQL's consistent reads may still see the snapshot from before a
                // concurrent revocation, even after a locking read sees the new data.
                // Fail closed if the selection's snapshot differs from locked grants.
                $snapshotRoleIds = $this->permissions->roleIdsForUserInScope($actor, $scope);
                $currentRoleIds = DB::table('model_has_roles')
                    ->where('model_type', $actor->getMorphClass())
                    ->where('model_id', $actor->id)
                    ->where('finance_scope_id', $scope->id)
                    ->orderBy('role_id')->lockForUpdate()->pluck('role_id')
                    ->map(fn ($id): int => (int) $id)->unique()->values()->all();
                if ($snapshotRoleIds !== $currentRoleIds) {
                    continue;
                }

                $grantQuery = RoleCategoryPermission::query()->whereIn('role_id', $currentRoleIds)->orderBy('id');
                $columns = ['id', 'role_id', 'category_id', 'sub_category_id'];
                $currentGrants = (clone $grantQuery)->lockForUpdate()->get($columns)->toArray();
                $snapshotGrants = (clone $grantQuery)->get($columns)->toArray();
                if ($currentGrants !== $snapshotGrants) {
                    continue;
                }
                if (! app(CategoryScopeSnapshotLock::class)->matches((int) $scope->id)) {
                    continue;
                }
                $allowedIds = $this->categoryScopeService->includingArchived()->applyToTransactions(
                    Transaction::query()->forProject($project)->whereIn('id', $ids),
                    $actor,
                    FinanceContext::project($project),
                )->pluck('id');
                $canViewDetails = $permissionLock->allows($actor, $scope, 'transactions.view');
                foreach ($allowedIds as $id) {
                    $details[(int) $id] = $canViewDetails;
                }
            }

            return $details;
        });

        return $transactions
            ->filter(fn (array $row): bool => $row['source_project'] === null || array_key_exists((int) $row['id'], $authorizedDetails))
            ->map(function (array $row) use ($authorizedDetails): array {
                if ($row['source_project'] !== null) {
                    $row['_can_view_detail'] = $authorizedDetails[(int) $row['id']];
                }

                return $row;
            })
            ->values();
    }

    private function canViewOrganizationRollup(User $actor, FinanceScope $organization): bool
    {
        return FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
            ->where('user_id', $actor->id)->where('status', 'active')->exists()
            && $this->permissions->canInScope($actor, $organization, 'reports.rollup.view');
    }

    /**
     * @return list<int>
     */
    private function projectIdsWithPermission(
        FinanceScope $organization,
        User $actor,
        string $permission,
    ): array {
        $assignedScopeIds = $this->permissions->scopeIdsForUser($actor);

        if ($assignedScopeIds === []) {
            return [];
        }

        return Project::query()
            ->with('financeScope')
            ->whereHas('financeScope', fn (Builder $scope): Builder => $scope
                ->where('parent_scope_id', $organization->id))
            ->whereIn('finance_scope_id', $assignedScopeIds)
            ->whereExists(fn ($members) => $members->selectRaw('1')
                ->from('finance_scope_members')
                ->whereColumn('finance_scope_members.finance_scope_id', 'projects.finance_scope_id')
                ->where('finance_scope_members.user_id', $actor->id)
                ->where('finance_scope_members.status', 'active'))
            ->orderBy('name')
            ->get()
            ->filter(fn (Project $project): bool => $project->financeScope !== null
                && $this->permissions->canInScope($actor, $project->financeScope, $permission))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveTransaction(Transaction $transaction, FinanceScope $organization, string $organizationDate): array
    {
        $sourceSubCategory = $transaction->subCategory;
        $override = $transaction->categoryOverrides->first();

        if ($override?->targetSubCategory) {
            return $this->transactionRow(
                $transaction,
                $sourceSubCategory,
                $override->targetSubCategory,
                'override',
                $organizationDate,
            );
        }

        $mapping = $sourceSubCategory
            ? $this->mappingFor($sourceSubCategory, $organization, $organizationDate)
            : null;

        if ($mapping?->targetSubCategory) {
            return $this->transactionRow(
                $transaction,
                $sourceSubCategory,
                $mapping->targetSubCategory,
                'mapping',
                $organizationDate,
            );
        }

        return $this->transactionRow($transaction, $sourceSubCategory, null, 'unmapped', $organizationDate);
    }

    private function mappingFor(
        SubCategory $source,
        FinanceScope $organization,
        string $date,
    ): ?FinanceCategoryMapping {
        return FinanceCategoryMapping::query()
            ->where('source_sub_category_id', $source->id)
            ->where('target_scope_id', $organization->id)
            ->where('mapping_type', 'default')
            ->when($date, function (Builder $query, string $date): Builder {
                return $query
                    ->where(function (Builder $effectiveFrom) use ($date): void {
                        $effectiveFrom
                            ->whereNull('effective_from')
                            ->orWhereDate('effective_from', '<=', $date);
                    })
                    ->where(function (Builder $effectiveTo) use ($date): void {
                        $effectiveTo
                            ->whereNull('effective_to')
                            ->orWhereDate('effective_to', '>=', $date);
                    });
            })
            ->with('targetSubCategory.category')
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionRow(
        Transaction $transaction,
        ?SubCategory $sourceSubCategory,
        ?SubCategory $targetSubCategory,
        string $resolution,
        ?string $displayDate = null,
    ): array {
        return [
            'id' => $transaction->id,
            'name' => $transaction->name,
            'type' => $transaction->type,
            'amount' => $this->transactionAmount($transaction),
            'currency' => app(TransactionCurrencyReader::class)->historical($transaction),
            'transaction_date' => $displayDate ?? $transaction->transaction_date?->toDateString(),
            'resolution' => $resolution,
            'target_sub_category_id' => $targetSubCategory?->id,
            'target_category' => $targetSubCategory?->category?->name,
            'target_sub_category' => $targetSubCategory?->name,
            'source_scope_id' => $transaction->finance_scope_id,
            'source_project' => $transaction->project ? [
                'id' => $transaction->project->id,
                'name' => $transaction->project->name,
                'code' => $transaction->project->code,
            ] : null,
            'source_category' => $sourceSubCategory?->category?->name,
            'source_sub_category' => $sourceSubCategory?->name,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $transactions
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(Collection $transactions): Collection
    {
        return $transactions
            ->groupBy(fn (array $transaction): string => ($transaction['target_sub_category_id']
                ? 'sub_category:'.$transaction['target_sub_category_id']
                : 'unmapped').'|'.$transaction['currency'].($transaction['currency'] === 'UNKNOWN' ? '|'.$transaction['id'] : ''))
            ->map(function (Collection $items, string $key): array {
                $first = $items->first();
                $incomeTotal = $items
                    ->filter(fn (array $transaction): bool => $transaction['type'] === TransactionType::Income->value)
                    ->pipe(fn (Collection $transactions): BigDecimal => $this->sumAmounts($transactions->pluck('amount')));
                $expenseTotal = $items
                    ->filter(fn (array $transaction): bool => $transaction['type'] === TransactionType::Expense->value)
                    ->pipe(fn (Collection $transactions): BigDecimal => $this->sumAmounts($transactions->pluck('amount')));

                return [
                    'key' => $key,
                    'currency' => $first['currency'],
                    'target_sub_category_id' => $first['target_sub_category_id'],
                    'category' => $first['target_category'] ?? ($first['target_sub_category_id'] === null ? 'Unmapped' : null),
                    'sub_category' => $first['target_sub_category'] ?? ($first['target_sub_category_id'] === null ? 'Unmapped' : null),
                    'is_unmapped' => $first['target_sub_category_id'] === null,
                    'income_total' => $this->formatMoney($incomeTotal),
                    'expense_total' => $this->formatMoney($expenseTotal),
                    'net_total' => $this->formatMoney($incomeTotal->minus($expenseTotal)),
                    'transactions_count' => $items->count(),
                    'global_transactions_count' => $items->whereNull('source_project')->count(),
                    'project_transactions_count' => $items->whereNotNull('source_project')->count(),
                    'projects' => $items->filter(fn (array $item): bool => ($item['_can_view_detail'] ?? false) && $item['source_project'] !== null)
                        ->pluck('source_project')->unique('id')->values()->all(),
                    'transactions' => $items->filter(fn (array $item): bool => $item['_can_view_detail'] ?? false)
                        ->map(function (array $item): array {
                            unset($item['_can_view_detail']);

                            return $item;
                        })->values()->all(),
                ];
            })
            ->sortBy(fn (array $row): string => ($row['is_unmapped'] ? 'zzzz' : 'aaaa')
                .'|'.($row['category'] ?? '')
                .'|'.($row['sub_category'] ?? ''))
            ->values()->map(function (array $row, int $index): array {
                if ($row['currency'] === 'UNKNOWN') {
                    $row['key'] = 'unknown:'.$index;
                }

                return $row;
            });
    }

    /**
     * @param  array{date_from?: string|null, date_to?: string|null}  $filters
     * @return array{date_from: string|null, date_to: string|null}
     */
    private function normalizeFilters(array $filters): array
    {
        $validated = Validator::make($filters, [
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'type' => ['nullable', Rule::in(['income', 'expense'])],
            'currency' => ['nullable', 'string', 'regex:/^(?:[A-Za-z]{3}|UNKNOWN)$/i'],
        ])->validate();

        return [
            'date_from' => $this->normalizeDate($validated['date_from'] ?? null),
            'date_to' => $this->normalizeDate($validated['date_to'] ?? null),
            'type' => $validated['type'] ?? null,
            'currency' => isset($validated['currency']) ? strtoupper($validated['currency']) : null,
        ];
    }

    private function normalizeDate(?string $date): ?string
    {
        return $date ? CarbonImmutable::parse($date)->toDateString() : null;
    }

    private function transactionAmount(Transaction $transaction): string
    {
        return (string) $transaction->getRawOriginal('amount');
    }

    /**
     * @param  iterable<mixed>  $amounts
     */
    private function sumAmounts(iterable $amounts): BigDecimal
    {
        $total = BigDecimal::zero();

        foreach ($amounts as $amount) {
            $total = $total->plus((string) $amount);
        }

        return $total->toScale(3);
    }

    private function formatMoney(BigDecimal|string $amount): string
    {
        return (string) BigDecimal::of((string) $amount)->toScale(3);
    }
}
