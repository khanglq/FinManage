<?php

namespace App\Http\Controllers\Teams;

use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Teams\Concerns\ReadsTeamSnapshot;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamSettlementPayment;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Modules\TeamFunds\Application\AdjustClosedObligation;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamSettlementPaymentService;
use App\Services\Teams\TeamSettlementService;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class TeamSettlementController extends Controller
{
    use ReadsTeamSnapshot;
    public function __construct(
        private readonly TeamSettlementService $settlementService,
        private readonly TeamSettlementPaymentService $paymentService,
        private readonly PersonalFinanceScopeService $personalFinanceScopeService,
    ) {}

    public function index(Request $request, FinanceScope $team): Response
    {
        return $this->teamReadSnapshot($request, $team, 'teams.settlements.view', fn (FinanceScope $current): Response => $this->listing($request, $current));
    }

    public function paymentDateResolution(Request $request, FinanceScope $team, TeamMemberSettlement $settlement): JsonResponse
    {
        abort_unless((int) $settlement->finance_scope_id === (int) $team->id && (int) $settlement->member_user_id === (int) $request->user()->id, 404);
        $data = $request->validate(['scope_settings_version' => ['required', 'integer', 'min:0'],
            'date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i:s']]);
        return app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $team->id], function () use ($request, $team, $settlement, $data) {
            $scope = FinanceScope::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
            $user = $request->user();
            $member = \App\Models\FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $user->id)->where('status', 'active')->lockForUpdate()->exists();
            $active = \App\Models\User::query()->whereKey($user->id)->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($active && $member && app(\App\Infrastructure\Auth\ScopedPermissionReadLock::class)->allows($user, $scope, 'teams.settlements.view'), 403);
            $debt = TeamMemberSettlement::query()->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($settlement->id);
            abort_unless((int) $debt->member_user_id === (int) $user->id, 404);
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $scope->id, $data['scope_settings_version']);
            try {
                $zone = (string) $scope->business_timezone;
                $midnights = \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, '00:00:00');
                if (count($midnights) > 1 && $data['time'] !== '00:00:00') {
                    throw \Illuminate\Validation\ValidationException::withMessages(['time' => __('lang.scope_date_choice_repeated_time')]);
                }
                return response()->json(['timezone' => $zone,
                    'date_exists' => \App\Services\Scopes\LocalDateAnchor::dateHasInstants($data['date'], $zone),
                    'midnight_candidates' => $midnights,
                    'candidates' => \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, $data['time'])]);
            } catch (\InvalidArgumentException) {
                throw \Illuminate\Validation\ValidationException::withMessages(['date' => __('lang.business_timezone_unknown')]);
            }
        }, didWrite: static fn (): bool => false);
    }

    private function listing(Request $request, FinanceScope $team): Response
    {
        $user = $request->user();
        $canManage = $user->can('teams.settlements.manage');
        $canConfirm = $user->can('teams.settlements.confirm');
        $visible = app(CategoryScopeService::class)->includingArchived()
            ->applyToTransactions(Transaction::query(), $user, FinanceContext::team($team))->select('id');
        $settlementsQuery = TeamMemberSettlement::query()
            ->where('finance_scope_id', $team->id)
            ->with([
                'member:id,name,email',
                'batch:id,finance_scope_id,period_start,period_end,status,closed_at,currency',
                'splits.transaction.account',
                'payments' => fn ($query) => $query
                    ->select([
                        'id',
                        'settlement_id',
                        'finance_scope_id',
                        'member_user_id',
                        'team_payment_transaction_id',
                        'amount',
                        'status',
                        'initiated_by_user_id',
                        'confirmed_by_user_id',
                        'confirmed_at',
                        'rejected_by_user_id',
                        'rejected_at',
                        'rejection_reason',
                        'paid_at',
                    ])
                    ->with('teamTransaction.account')
                    ->orderByDesc('id'),
            ])
            ->orderByDesc('batch_id')
            ->orderBy('member_user_id');

        if (! $canManage && ! $canConfirm) {
            $settlementsQuery->where('member_user_id', $user->id);
        } else {
            $settlementsQuery->where(fn ($query) => $query->where('member_user_id', $user->id)
                ->orWhere(fn ($other) => $other->whereHas('splits')
                    ->whereDoesntHave('splits', fn ($splits) => $splits->whereNotIn('transaction_id', clone $visible))));
        }

        $pendingSplitsQuery = TeamTransactionSplit::query()
            ->where('finance_scope_id', $team->id)
            ->where('status', TeamTransactionSplit::STATUS_PENDING)
            ->with(['member:id,name,email', 'transaction:id,name,transaction_date,amount,account_id,currency_snapshot', 'transaction.account:id,currency'])
            ->orderBy('member_user_id')
            ->orderBy('id');

        if (! $canManage && ! $canConfirm) {
            $pendingSplitsQuery->where('member_user_id', $user->id);
        }
        $pendingSplitsQuery->whereIn('transaction_id', clone $visible);

        $personalScope = $this->personalFinanceScopeService->getOrCreateForUser($user);
        abort_if($personalScope->active_change_id !== null, 409, __('lang.scope_change_in_progress'));

        $settlements = $settlementsQuery->get();
        // Only load payment evidence for settlements already visible under Team permissions.
        $manualRates = DB::table('team_settlement_manual_rates')
            ->whereIn('payment_id', $settlements->flatMap(fn (TeamMemberSettlement $settlement) => $settlement->payments->pluck('id')))
            ->get(['payment_id', 'personal_currency', 'team_currency', 'personal_amount', 'team_amount', 'rate', 'component_allocations'])
            ->keyBy('payment_id');
        $adjustments = DB::table('settlement_adjustments')->leftJoin('users as approver', 'approver.id', '=', 'settlement_adjustments.approved_by_user_id')
            ->whereIn('settlement_adjustments.team_member_settlement_id', $settlements->pluck('id'))
            ->orderBy('settlement_adjustments.id')->get(['settlement_adjustments.id', 'settlement_adjustments.team_member_settlement_id',
                'settlement_adjustments.amount', 'settlement_adjustments.reason', 'settlement_adjustments.approved_by_user_id',
                'settlement_adjustments.created_at', 'approver.name as approver_name'])
            ->groupBy('team_member_settlement_id');
        $settlementTransactionIds = $settlements->flatMap(fn (TeamMemberSettlement $settlement) => $settlement->splits->pluck('transaction_id'))->unique()->values();
        $visibleSettlementIds = (clone $visible)->whereIn('id', $settlementTransactionIds)->pluck('id')->flip();
        $timezoneHistory = $this->timezoneHistory($team, $settlements, $visible, (int) $user->id);
        $settlements->each(function (TeamMemberSettlement $settlement) use ($visibleSettlementIds, $adjustments, $timezoneHistory, $user, $personalScope, $manualRates): void {
            $history = $adjustments->get($settlement->id, collect())->map(function ($entry) {
                $entry->created_at = $entry->created_at ? \Carbon\CarbonImmutable::parse($entry->created_at, 'UTC')->toISOString() : null;
                return $entry;
            });
            $total = $history->reduce(fn (BigDecimal $sum, $item): BigDecimal => $sum->plus($item->amount), BigDecimal::zero());
            $effectiveDue = BigDecimal::of($settlement->amount_due)->plus($total);
            $pending = $settlement->payments->where('status', TeamSettlementPayment::STATUS_PENDING_CONFIRMATION)
                ->reduce(fn (BigDecimal $sum, TeamSettlementPayment $payment): BigDecimal => $sum->plus($payment->amount), BigDecimal::zero());
            $settlement->setAttribute('adjustments', $history->values());
            $settlement->setAttribute('effective_due', (string) $effectiveDue->toScale(3));
            $settlement->setAttribute('available_amount', (string) $effectiveDue->minus($settlement->amount_paid)->minus($pending)->toScale(3));
            $currencies = $settlement->splits->map(function (TeamTransactionSplit $split): string {
                return $split->transaction
                    ? strtoupper(trim((string) app(TransactionCurrencyReader::class)->resolve($split->transaction)))
                    : '';
            })->unique();
            $settlement->setAttribute('currency', $currencies->count() === 1 && ! $currencies->contains('') ? $currencies->first() : 'UNKNOWN');
            $basis = (int) $settlement->member_user_id === (int) $user->id
                ? DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)
                    ->where('personal_scope_id', $personalScope->id)->orderByDesc('version')->first()
                : null;
            $settlement->setAttribute('requires_manual_rate', $basis !== null
                && app(\App\Services\Scopes\ManualSettlementAllocation::class)->requiresUserRate($basis));
            $settlement->setAttribute('personal_currency', $basis?->personal_currency);
            $settlement->setAttribute('visible_splits', $settlement->splits
                ->filter(fn (TeamTransactionSplit $split) => $visibleSettlementIds->has($split->transaction_id))
                ->map(fn (TeamTransactionSplit $split): array => ['id' => $split->id, 'amount' => $split->amount,
                    'transaction_name' => $split->transaction?->name, 'transaction_date' => $split->transaction?->transaction_date?->toDateString()])
                ->values()->all());
            $settlement->setAttribute('timezone_history', $timezoneHistory[$settlement->id] ?? []);
            $settlement->unsetRelation('splits');
            $settlement->payments->each(function (TeamSettlementPayment $payment) use ($manualRates): void {
                $manual = $manualRates->get($payment->id);
                $components = $manual ? json_decode((string) $manual->component_allocations, true) : null;
                $hasUnpriced = is_array($components) && collect($components)->contains(
                    fn ($entry): bool => is_array($entry) && array_key_exists('personal_amount', $entry) && $entry['personal_amount'] === null
                );
                // A stored internal 1:1 placeholder is not a rate entered by the payer.
                $payment->setAttribute('original_manual_rate', $manual && $hasUnpriced && $manual->personal_currency !== $manual->team_currency
                    ? ['rate' => $manual->rate, 'personal_currency' => $manual->personal_currency, 'team_currency' => $manual->team_currency,
                        'personal_amount' => (string) BigDecimal::of((string) $manual->personal_amount)->toScale(3),
                        'team_amount' => (string) BigDecimal::of((string) $manual->team_amount)->toScale(3)] : null);
                $currency = $payment->teamTransaction ? app(TransactionCurrencyReader::class)->resolve($payment->teamTransaction) : null;
                $payment->setAttribute('currency', strtoupper(trim((string) $currency)) ?: 'UNKNOWN');
                $payment->unsetRelation('teamTransaction');
            });
        });
        $pendingSplits = $pendingSplitsQuery->get()->each(function (TeamTransactionSplit $split): void {
            $currency = $split->transaction ? app(TransactionCurrencyReader::class)->resolve($split->transaction) : null;
            $split->setAttribute('currency', strtoupper(trim((string) $currency)) ?: 'UNKNOWN');
            $split->transaction?->unsetRelation('account');
        });

        return Inertia::render('Teams/Settlements/Index', [
            'team' => ['id' => $team->id, 'name' => $team->name, 'code' => $team->code],
            'batches' => TeamSettlementBatch::query()
                ->where('finance_scope_id', $team->id)
                ->latest('period_end')
                ->get(),
            'settlements' => $settlements,
            'pending_splits' => $pendingSplits,
            'team_accounts' => Account::query()
                ->where('finance_scope_id', $team->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'currency']),
            'team_income_sub_categories' => SubCategory::query()
                ->where('finance_scope_id', $team->id)
                ->where('is_active', true)
                ->whereHas('category', fn ($query) => $query->where('type', 'income')->where('is_active', true))
                ->with('category:id,name')
                ->orderBy('name')
                ->get(['id', 'category_id', 'name']),
            'personal_accounts' => Account::query()
                ->where('finance_scope_id', $personalScope->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'currency']),
            'personal_settings_version' => (int) $personalScope->settings_version,
            'personal_expense_sub_categories' => SubCategory::query()
                ->where('finance_scope_id', $personalScope->id)
                ->where('is_active', true)
                ->whereHas('category', fn ($query) => $query->where('type', 'expense')->where('is_active', true))
                ->with('category:id,name')
                ->orderBy('name')
                ->get(['id', 'category_id', 'name']),
            'can_manage' => $team->status === 'active' && $canManage,
            'can_confirm' => $team->status === 'active' && $canConfirm,
            'current_user_id' => $user->id,
        ]);
    }

    /** Return only historical settlements and splits visible under the current Team permissions. */
    private function timezoneHistory(FinanceScope $team, \Illuminate\Support\Collection $settlements, $visible, int $actorId): array
    {
        if ($settlements->isEmpty()) return [];
        $items = DB::table('migration_items as item')->join('migration_runs as run', 'run.id', '=', 'item.migration_run_id')
            ->where('run.scope_id', $team->id)->where('run.run_type', 'timezone_change')->where('run.status', 'published')
            ->where('item.source_table', 'team_settlement_batches')
            ->whereIn('item.source_key', $settlements->pluck('batch_id')->unique()->map(fn ($id) => (string) $id)->all())
            ->orderByDesc('run.id')->get(['item.before_data', 'run.id as run_id', 'run.published_at']);
        $snapshots = [];
        $transactionIds = [];
        foreach ($items as $item) {
            $before = json_decode((string) $item->before_data, true, 512, JSON_THROW_ON_ERROR);
            $snapshot = $before['published_snapshot'] ?? null;
            if (! is_array($snapshot)) continue;
            $snapshots[] = [$item, $snapshot];
            foreach (($snapshot['splits'] ?? []) as $split) $transactionIds[] = (int) ($split['transaction_id'] ?? 0);
        }
        $visibleIds = (clone $visible)->where('finance_scope_id', $team->id)->whereIn('id', array_unique($transactionIds))->pluck('id')->flip();
        $allowedSettlements = $settlements->keyBy('id');
        $history = [];
        foreach ($snapshots as [$item, $snapshot]) {
            foreach (($snapshot['settlements'] ?? []) as $saved) {
                $id = (int) ($saved['id'] ?? 0);
                $current = $allowedSettlements->get($id);
                if (! $current || (int) $current->batch_id !== (int) ($snapshot['batch']['id'] ?? 0)) continue;
                $splits = array_values(array_filter($snapshot['splits'] ?? [], fn ($split) => (int) ($split['team_member_settlement_id'] ?? 0) === $id));
                if ((int) $current->member_user_id !== $actorId
                    && collect($splits)->contains(fn ($split) => ! $visibleIds->has((int) ($split['transaction_id'] ?? 0)))) continue;
                $adjustments = collect($snapshot['adjustments'] ?? [])->filter(fn ($adjustment) => (int) ($adjustment['team_member_settlement_id'] ?? 0) === $id);
                $effectiveDue = $adjustments->reduce(fn (BigDecimal $sum, $adjustment): BigDecimal => $sum->plus((string) $adjustment['amount']),
                    BigDecimal::of((string) ($saved['amount_due'] ?? '0')));
                $history[$id][] = [
                    'run_id' => (int) $item->run_id,
                    'timezone' => $snapshot['timezone'] ?? null,
                    'period_start' => substr((string) ($snapshot['batch']['period_start'] ?? ''), 0, 10),
                    'period_end' => substr((string) ($snapshot['batch']['period_end'] ?? ''), 0, 10),
                    'currency' => $snapshot['batch']['currency'] ?? null,
                    'amount_due' => (string) BigDecimal::of((string) ($saved['amount_due'] ?? '0'))->toScale(3),
                    'amount_paid' => (string) BigDecimal::of((string) ($saved['amount_paid'] ?? '0'))->toScale(3),
                    'effective_due' => (string) $effectiveDue->toScale(3),
                    'adjustments' => $adjustments->map(fn ($adjustment) => ['id' => (int) $adjustment['id'],
                        'amount' => (string) $adjustment['amount'], 'reason' => $adjustment['reason'] ?? null])->values()->all(),
                    'payments' => collect($snapshot['payments'] ?? [])->filter(fn ($payment) => (int) ($payment['settlement_id'] ?? 0) === $id)
                        ->map(fn ($payment) => ['id' => (int) $payment['id'], 'amount' => (string) $payment['amount'],
                            'status' => $payment['status'], 'paid_at' => $payment['paid_at']])->values()->all(),
                    'visible_splits' => collect($splits)->filter(fn ($split) => $visibleIds->has((int) ($split['transaction_id'] ?? 0)))
                        ->map(fn ($split) => ['id' => (int) $split['id'], 'amount' => (string) $split['amount']])->values()->all(),
                ];
            }
        }
        return $history;
    }

    public function dateResolution(Request $request, FinanceScope $team): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i:s'],
            'scope_settings_version' => ['required', 'integer', 'min:0']]);
        return response()->json($this->settlementService->dateResolution($team, $request->user(), $data['date'], $data['time'], $data['scope_settings_version']));
    }

    public function preview(Request $request, FinanceScope $team): JsonResponse
    {
        $data = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'scope_settings_version' => ['nullable', 'integer', 'min:0'],
            'date_resolutions' => ['sometimes', 'array:period_start,period_end'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
        ]);

        return response()->json($this->settlementService->preview($team, $data['period_start'], $data['period_end'], $request->user(), $data['scope_settings_version'] ?? null, true, $data['date_resolutions'] ?? []));
    }

    public function close(Request $request, FinanceScope $team): RedirectResponse
    {
        $data = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'expected_preview' => ['required', 'string'],
        ]);

        $this->settlementService->closeBatch(
            $team,
            $data['period_start'],
            $data['period_end'],
            $request->user(),
            $data['expected_preview'],
        );

        return back()->with('success', __('lang.team_settlement_closed'));
    }

    public function submitPayment(
        Request $request,
        FinanceScope $team,
        TeamMemberSettlement $settlement,
    ): RedirectResponse {
        abort_unless((int) $settlement->finance_scope_id === (int) $team->id, 404);
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'team_account_id' => ['required', 'integer'],
            'team_sub_category_id' => ['required', 'integer'],
            'personal_account_id' => ['required', 'integer'],
            'personal_sub_category_id' => ['required', 'integer'],
            'paid_at' => ['required', 'date'],
            'date_resolutions' => ['sometimes', 'array:paid_at'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'scope_settings_version' => ['nullable', 'integer', 'min:0'],
            'linked_settings_version' => ['nullable', 'integer', 'min:0'],
            'exchange_rate' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->paymentService->submitPayment(
            $settlement,
            $data['amount'],
            $request->user(),
            $data,
        );

        return back()->with('success', __('lang.team_settlement_payment_submitted'));
    }

    public function confirm(
        Request $request,
        FinanceScope $team,
        TeamSettlementPayment $payment,
    ): RedirectResponse {
        abort_unless((int) $payment->finance_scope_id === (int) $team->id, 404);
        $this->paymentService->confirmPayment($payment, $request->user());

        return back()->with('success', __('lang.team_settlement_payment_confirmed'));
    }

    public function reject(
        Request $request,
        FinanceScope $team,
        TeamSettlementPayment $payment,
    ): RedirectResponse {
        abort_unless((int) $payment->finance_scope_id === (int) $team->id, 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $this->paymentService->rejectPayment($payment, $request->user(), $data['reason'] ?? null);

        return back()->with('success', __('lang.team_settlement_payment_rejected'));
    }

    public function adjust(Request $request, FinanceScope $team, TeamMemberSettlement $settlement, AdjustClosedObligation $adjustment): RedirectResponse
    {
        abort_unless((int) $settlement->finance_scope_id === (int) $team->id, 404);
        $data = $request->validate(['amount' => ['required', 'string', 'regex:/^-?\d{1,15}(?:\.\d{1,3})?$/'],
            'reason' => ['required', 'string', 'max:2000'], 'idempotency_key' => ['required', 'uuid']]);
        $adjustment->handle($request->user(), $settlement, $data['amount'], $data['reason'], $data['idempotency_key']);

        return back()->with('success', __('lang.team_settlement_adjusted'));
    }
}
