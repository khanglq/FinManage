<?php

namespace App\Http\Controllers\Teams;

use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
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
    public function __construct(
        private readonly TeamSettlementService $settlementService,
        private readonly TeamSettlementPaymentService $paymentService,
        private readonly PersonalFinanceScopeService $personalFinanceScopeService,
    ) {}

    public function index(Request $request, FinanceScope $team): Response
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

        $settlements = $settlementsQuery->get();
        $adjustments = DB::table('settlement_adjustments')->leftJoin('users as approver', 'approver.id', '=', 'settlement_adjustments.approved_by_user_id')
            ->whereIn('settlement_adjustments.team_member_settlement_id', $settlements->pluck('id'))
            ->orderBy('settlement_adjustments.id')->get(['settlement_adjustments.id', 'settlement_adjustments.team_member_settlement_id',
                'settlement_adjustments.amount', 'settlement_adjustments.reason', 'settlement_adjustments.approved_by_user_id',
                'settlement_adjustments.created_at', 'approver.name as approver_name'])
            ->groupBy('team_member_settlement_id');
        $settlementTransactionIds = $settlements->flatMap(fn (TeamMemberSettlement $settlement) => $settlement->splits->pluck('transaction_id'))->unique()->values();
        $visibleSettlementIds = (clone $visible)->whereIn('id', $settlementTransactionIds)->pluck('id')->flip();
        $settlements->each(function (TeamMemberSettlement $settlement) use ($visibleSettlementIds, $adjustments): void {
            $history = $adjustments->get($settlement->id, collect());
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
            $settlement->setAttribute('visible_splits', $settlement->splits
                ->filter(fn (TeamTransactionSplit $split) => $visibleSettlementIds->has($split->transaction_id))
                ->map(fn (TeamTransactionSplit $split): array => ['id' => $split->id, 'amount' => $split->amount,
                    'transaction_name' => $split->transaction?->name, 'transaction_date' => $split->transaction?->transaction_date?->toDateString()])
                ->values()->all());
            $settlement->unsetRelation('splits');
            $settlement->payments->each(function (TeamSettlementPayment $payment): void {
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
            'personal_expense_sub_categories' => SubCategory::query()
                ->where('finance_scope_id', $personalScope->id)
                ->where('is_active', true)
                ->whereHas('category', fn ($query) => $query->where('type', 'expense')->where('is_active', true))
                ->with('category:id,name')
                ->orderBy('name')
                ->get(['id', 'category_id', 'name']),
            'can_manage' => $canManage,
            'can_confirm' => $canConfirm,
            'current_user_id' => $user->id,
        ]);
    }

    public function preview(Request $request, FinanceScope $team): JsonResponse
    {
        $data = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
        ]);

        return response()->json($this->settlementService->preview($team, $data['period_start'], $data['period_end'], $request->user()));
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
