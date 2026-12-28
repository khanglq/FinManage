<?php

namespace App\Http\Controllers\Teams;

use App\Enums\FinanceScopeType;
use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Teams\Concerns\ReadsTeamSnapshot;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\TeamContribution;
use App\Models\TeamSettlementBatch;
use App\Models\Transaction;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Scopes\ScopeAccessService;
use App\Services\Scopes\BusinessTimezone;
use App\Services\Scopes\WorkspaceEntryResolver;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamCurrencyGuard;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    use ReadsTeamSnapshot;
    public function __construct(
        private readonly TeamScopeService $teamScopeService,
        private readonly ScopeAccessService $scopeAccessService,
    ) {}

    public function index(Request $request): Response
    {
        $entry = app(WorkspaceEntryResolver::class);
        $entry->prime($request->user());
        $teams = $this->scopeAccessService
            ->accessibleScopes($request->user(), FinanceScopeType::Team->value);
        $memberCounts = FinanceScopeMember::query()
            ->selectRaw('finance_scope_id, COUNT(*) as aggregate')
            ->whereIn('finance_scope_id', $teams->pluck('id'))
            ->where('status', 'active')
            ->groupBy('finance_scope_id')
            ->pluck('aggregate', 'finance_scope_id');

        return Inertia::render('Teams/Index', [
            'timezone_options' => app(BusinessTimezone::class)->options(),
            'default_timezone' => app(BusinessTimezone::class)->forNewScope(),
            'teams' => $teams->map(fn (FinanceScope $team): array => [
                'id' => $team->id,
                'name' => $team->name,
                'code' => $team->code,
                'status' => $team->status,
                'description' => $team->metadata['description'] ?? null,
                'member_count' => (int) ($memberCounts[$team->id] ?? 0),
                'is_owner' => (int) $team->owner_user_id === (int) $request->user()->id,
                'entry_url' => $entry->team($request->user(), $team),
            ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'business_timezone' => ['nullable', 'string', 'timezone:all_with_bc'],
            'creation_request_id' => ['nullable', 'uuid'],
        ]);

        $key = $data['creation_request_id'] ?? null;
        unset($data['creation_request_id']);
        $team = app(\App\Services\Scopes\ScopeCreationRequest::class)->run(
            $request->user(), 'team', $key, $data,
            fn (): FinanceScope => $this->teamScopeService->createTeam($request->user(), $data),
        );

        return redirect()
            ->route('teams.show', $team->code)
            ->with('success', __('lang.team_created'));
    }

    public function show(Request $request, FinanceScope $team): Response
    {
        return $this->teamReadSnapshot($request, $team, 'teams.view', fn (FinanceScope $current): Response => $this->dashboard($request, $current));
    }

    private function dashboard(Request $request, FinanceScope $team): Response
    {
        $categoryScope = app(CategoryScopeService::class)->includingArchived();
        $context = FinanceContext::team($team);
        $canViewTransactions = $request->user()->can('transactions.view');
        $canViewAccounts = $request->user()->can('accounts.view');
        $canViewBalance = $request->user()->can('accounts.balance.view');
        $canViewContributions = $request->user()->can('teams.contributions.view');
        $canViewSettlements = $request->user()->can('teams.settlements.view');
        $visibleTransactions = $categoryScope->applyToTransactions(Transaction::query(), $request->user(), $context);
        $visibleIds = (clone $visibleTransactions)->select('id');
        $hasHiddenTransactions = Transaction::query()->where('finance_scope_id', $team->id)
            ->whereNotIn('id', $visibleIds)->exists();
        $memberCount = FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('status', 'active')
            ->count();
        $balances = [];
        $unknownAccountCurrencyCount = 0;
        $unknownCurrencyCount = 0;
        foreach (Account::withTrashed()->where('finance_scope_id', $team->id)->cursor() as $account) {
            $currency = strtoupper(trim((string) $account->currency));
            if ($currency === '' || $currency === 'UNKNOWN') {
                $unknownAccountCurrencyCount++;

                continue;
            }
            $balances[$currency] = ($balances[$currency] ?? BigDecimal::zero())->plus($account->opening_balance);
        }
        $reader = app(TransactionCurrencyReader::class);
        foreach ((clone $visibleTransactions)->where('status', 'settled')->with('account')->get() as $transaction) {
            $currency = strtoupper($reader->resolve($transaction) ?: 'UNKNOWN');
            if ($currency === 'UNKNOWN') {
                $unknownCurrencyCount++;

                continue;
            }
            $balances[$currency] ??= BigDecimal::zero();
            $balances[$currency] = match ($transaction->type) {
                TransactionType::Income->value => $balances[$currency]->plus($transaction->amount),
                TransactionType::Expense->value => $balances[$currency]->minus($transaction->amount),
                default => $balances[$currency],
            };
        }
        $currencyStatus = null;
        if ($hasHiddenTransactions || ! $canViewAccounts || ! $canViewBalance || $unknownCurrencyCount || $unknownAccountCurrencyCount) {
            $balances = [];
        } elseif ($balances === []) {
            $empty = app(TeamCurrencyGuard::class)->forEmptyTotals($team);
            $currencyStatus = $empty['status'];
            if ($empty['currency'] !== null) {
                $balances[$empty['currency']] = BigDecimal::zero();
            }
        }
        ksort($balances);
        $balances = array_map(fn (BigDecimal $value): string => (string) $value->toScale(3), $balances);

        return Inertia::render('Teams/Show', [
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'code' => $team->code,
                'status' => $team->status,
                'description' => $team->metadata['description'] ?? null,
                'owner_user_id' => $team->owner_user_id,
            ],
            'member_count' => $memberCount,
            'unknown_currency_count' => $canViewTransactions ? $unknownCurrencyCount : 0,
            'unknown_account_currency_count' => $canViewAccounts ? $unknownAccountCurrencyCount : 0,
            'summary' => [
                'member_count' => $memberCount,
                'account_total' => $canViewAccounts ? Account::query()->where('finance_scope_id', $team->id)->count() : null,
                'transaction_total' => $canViewTransactions ? (clone $visibleTransactions)->count() : null,
                'pending_contribution_total' => $canViewContributions ? TeamContribution::query()
                    ->where('finance_scope_id', $team->id)
                    ->whereHas('operation.teamInflowLink.transaction', fn ($query) => $categoryScope
                        ->applyToTransactions($query, $request->user(), $context))
                    ->whereHas('operation', fn ($query) => $query->where('status', 'pending_confirmation'))
                    ->count() : null,
                'open_settlement_total' => $canViewSettlements ? TeamSettlementBatch::query()
                    ->where('finance_scope_id', $team->id)
                    ->whereIn('status', [
                        TeamSettlementBatch::STATUS_DRAFT,
                        TeamSettlementBatch::STATUS_CLOSED,
                        TeamSettlementBatch::STATUS_SETTLING,
                    ])
                    ->count() : null,
                'balance' => count($balances) === 1 ? reset($balances) : null,
            ],
            'balance_by_currency' => $balances,
            'team_currency_status' => $currencyStatus,
            'shortcuts' => [
                'accounts' => route('teams.accounts.index', $team->code, false),
                'transactions' => route('teams.transactions.index', $team->code, false),
                'contributions' => route('teams.contributions.index', $team->code, false),
                'settlements' => route('teams.settlements.index', $team->code, false),
                'reports' => route('teams.reports.index', $team->code, false),
            ],
            'can_manage_members' => $request->user()->can('teams.members.manage'),
        ]);
    }
}
