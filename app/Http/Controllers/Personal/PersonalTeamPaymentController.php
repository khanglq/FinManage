<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\Concerns\ResolvesPersonalFinanceScope;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementPayment;
use App\Services\Teams\TeamSettlementPaymentService;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class PersonalTeamPaymentController extends Controller
{
    use ResolvesPersonalFinanceScope;

    public function index(Request $request): Response
    {
        return $this->personalReadSnapshot($request,
            fn (FinanceScope $scope): Response => $this->listing($request, $scope),
            visibleLinkedScopeIds: fn (): array => TeamMemberSettlement::query()->where('member_user_id', $request->user()->id)
                ->distinct()->pluck('finance_scope_id')->all());
    }

    private function listing(Request $request, FinanceScope $personal): Response
    {
        $debts = TeamMemberSettlement::query()->where('member_user_id', $request->user()->id)
            ->with(['financeScope:id,name,code,status,settings_version', 'batch:id,period_start,period_end,currency',
                'payments' => fn ($query) => $query->where('status', TeamSettlementPayment::STATUS_PENDING_CONFIRMATION)])
            ->orderByDesc('id')->get();
        $adjustments = DB::table('settlement_adjustments')->whereIn('team_member_settlement_id', $debts->pluck('id'))
            ->orderBy('id')->get(['team_member_settlement_id', 'amount'])->groupBy('team_member_settlement_id');

        $obligations = $debts->map(function (TeamMemberSettlement $debt) use ($adjustments, $personal): array {
            $pending = $debt->payments->reduce(fn (BigDecimal $sum, TeamSettlementPayment $payment): BigDecimal => $sum->plus($payment->amount), BigDecimal::zero());
            $adjustment = ($adjustments->get($debt->id) ?? collect())->reduce(fn (BigDecimal $sum, $row): BigDecimal => $sum->plus($row->amount), BigDecimal::zero());
            $available = BigDecimal::of($debt->amount_due)->plus($adjustment)->minus($debt->amount_paid)->minus($pending);
            $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $debt->id)
                ->where('personal_scope_id', $personal->id)->orderByDesc('version')->first();
            $manual = $basis && app(\App\Services\Scopes\ManualSettlementAllocation::class)->requiresUserRate($basis);
            $personalAvailable = null;
            $proof = $basis ? json_decode((string) $basis->source_evidence, true) : null;
            // Show a known full remainder only when no later reservation or adjustment can alter it.
            // Other cases remain unspecified until payment validation calculates the exact amount.
            if ($basis && ! $manual && is_array($proof) && empty($proof['payment_components'])
                && $basis->personal_remaining !== null && $basis->personal_currency === $personal->currency_code
                && $basis->team_currency === $debt->batch?->currency && $available->isPositive()
                && $available->isEqualTo((string) $basis->team_remaining)
                && ! app(\App\Services\Scopes\ManualSettlementAllocation::class)->hasUntrackedAdjustments($basis)
                && ! DB::table('team_settlement_currency_allocations as a')
                    ->join('team_settlement_payments as p', 'p.id', '=', 'a.payment_id')->where('a.basis_id', $basis->id)
                    ->whereIn('p.status', ['pending_confirmation', 'confirmed'])->exists()
                && ! DB::table('team_settlement_manual_rates as m')
                    ->join('team_settlement_payments as p', 'p.id', '=', 'm.payment_id')->where('m.basis_id', $basis->id)
                    ->whereIn('p.status', ['pending_confirmation', 'confirmed'])->exists()) {
                $personalAvailable = (string) BigDecimal::of((string) $basis->personal_remaining)->toScale(3);
            }

            return [
                'id' => $debt->id,
                'team' => $debt->financeScope ? ['name' => $debt->financeScope->name, 'status' => $debt->financeScope->status, 'settings_version' => (int) $debt->financeScope->settings_version] : null,
                'period_start' => $debt->batch?->period_start?->toDateString(),
                'period_end' => $debt->batch?->period_end?->toDateString(),
                'currency' => $debt->batch?->currency ?: 'UNKNOWN',
                'requires_manual_rate' => (bool) $manual,
                'personal_currency' => $personal->currency_code,
                'personal_amount_available' => $personalAvailable,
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
            'date_resolutions' => ['sometimes', 'array:paid_at'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'scope_settings_version' => ['nullable', 'integer', 'min:0'],
            'linked_settings_version' => ['nullable', 'integer', 'min:0'],
            'exchange_rate' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:2000'],
            'team_account_id' => ['prohibited'],
            'team_sub_category_id' => ['prohibited'],
        ]);
        app(TeamSettlementPaymentService::class)->submitPayment($settlement, $data['amount'], $request->user(), $data, 'personal');

        return back()->with('success', __('lang.team_settlement_payment_submitted'));
    }
}
