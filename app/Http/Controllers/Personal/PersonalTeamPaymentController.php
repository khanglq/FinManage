<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\SubCategory;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementPayment;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamSettlementPaymentService;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class PersonalTeamPaymentController extends Controller
{
    public function index(Request $request): Response
    {
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($request->user());
        $debts = TeamMemberSettlement::query()->where('member_user_id', $request->user()->id)
            ->with(['financeScope:id,name,code,status', 'batch:id,period_start,period_end,currency',
                'payments' => fn ($query) => $query->where('status', TeamSettlementPayment::STATUS_PENDING_CONFIRMATION)])
            ->orderByDesc('id')->get();
        $adjustments = DB::table('settlement_adjustments')->whereIn('team_member_settlement_id', $debts->pluck('id'))
            ->orderBy('id')->get(['team_member_settlement_id', 'amount'])->groupBy('team_member_settlement_id');

        $obligations = $debts->map(function (TeamMemberSettlement $debt) use ($adjustments): array {
            $pending = $debt->payments->reduce(fn (BigDecimal $sum, TeamSettlementPayment $payment): BigDecimal => $sum->plus($payment->amount), BigDecimal::zero());
            $adjustment = ($adjustments->get($debt->id) ?? collect())->reduce(fn (BigDecimal $sum, $row): BigDecimal => $sum->plus($row->amount), BigDecimal::zero());
            $available = BigDecimal::of($debt->amount_due)->plus($adjustment)->minus($debt->amount_paid)->minus($pending);

            return [
                'id' => $debt->id,
                'team' => $debt->financeScope ? ['name' => $debt->financeScope->name, 'status' => $debt->financeScope->status] : null,
                'period_start' => $debt->batch?->period_start?->toDateString(),
                'period_end' => $debt->batch?->period_end?->toDateString(),
                'currency' => $debt->batch?->currency ?: 'UNKNOWN',
                'amount_due' => $debt->amount_due,
                'amount_adjustment' => (string) $adjustment->toScale(3),
                'amount_paid' => $debt->amount_paid,
                'amount_pending' => (string) $pending->toScale(3),
                'amount_available' => (string) $available->toScale(3),
                'status' => $debt->status,
            ];
        });

        return Inertia::render('Personal/TeamPayments/Index', [
            'obligations' => $obligations,
            'personal_accounts' => Account::query()->where('finance_scope_id', $personal->id)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name', 'currency']),
            'personal_expense_sub_categories' => SubCategory::query()->where('finance_scope_id', $personal->id)->where('is_active', true)
                ->whereHas('category', fn ($query) => $query->where('finance_scope_id', $personal->id)->where('type', 'expense')->where('is_active', true))
                ->whereDoesntHave('children')->with('category:id,name')->orderBy('name')->get(['id', 'category_id', 'name', 'path'])
                ->filter(fn (SubCategory $leaf): bool => ! $leaf->ancestors()->withTrashed()->get()
                    ->contains(fn (SubCategory $ancestor): bool => ! $ancestor->is_active || $ancestor->trashed()))->values(),
        ]);
    }

    public function store(Request $request, TeamMemberSettlement $settlement): RedirectResponse
    {
        abort_unless((int) $settlement->member_user_id === (int) $request->user()->id, 404);
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'personal_account_id' => ['required', 'integer'],
            'personal_sub_category_id' => ['required', 'integer'],
            'paid_at' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
            'team_account_id' => ['prohibited'],
            'team_sub_category_id' => ['prohibited'],
        ]);
        app(TeamSettlementPaymentService::class)->submitPayment($settlement, $data['amount'], $request->user(), $data, 'personal');

        return back()->with('success', __('lang.team_settlement_payment_submitted'));
    }
}
