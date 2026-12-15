<?php

namespace App\Http\Controllers\Personal;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceOperationTransactionRole;
use App\Enums\TeamContributionEntryMode;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\Concerns\ResolvesPersonalFinanceScope;
use App\Http\Requests\Personal\StorePersonalContributionRequest;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\SubCategory;
use App\Models\TeamContribution;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Teams\TeamContributionService;
use App\Services\Teams\TeamContributionSettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PersonalContributionController extends Controller
{
    use ResolvesPersonalFinanceScope;

    public function __construct(
        private readonly TeamContributionService $contributions,
        private readonly TeamContributionSettingService $settings,
        private readonly PermissionProvider $permissions,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $personalScope = $this->personalScope($request);
        $teams = FinanceScopeMember::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->with('financeScope')
            ->get()
            ->pluck('financeScope')
            ->filter(fn (?FinanceScope $team): bool => $team !== null
                && (string) $team->status === 'active'
                && $this->permissions->canInScope($user, $team, 'teams.contributions.create'))
            ->map(function (FinanceScope $team) use ($user): array {
                $configured = $this->settings->readyForContribution($team);
                $hasReviewer = $configured && $this->settings->hasIndependentReviewer($team, $user);

                return [
                    'id' => $team->id,
                    'name' => $team->name,
                    'is_ready' => $configured && $hasReviewer,
                    'needs_setup' => ! $configured,
                    'missing_reviewer' => $configured && ! $hasReviewer,
                ];
            })
            ->values();

        $items = TeamContribution::query()
            ->where('contributor_user_id', $user->id)
            ->with(['operation.transactionLinks.transaction.account', 'team:id,name'])
            ->latest('contributed_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (TeamContribution $contribution): array => [
                'id' => $contribution->finance_operation_id,
                'team' => [
                    'id' => $contribution->team?->id,
                    'name' => $contribution->team?->name,
                ],
                'amount' => $contribution->amount,
                'currency' => $this->contributionCurrency($contribution),
                'entry_mode' => $contribution->entry_mode->value,
                'status' => $contribution->operation->status->value,
                'contributed_at' => $contribution->contributed_at?->toDateString(),
                'rejection_reason' => $contribution->operation->rejection_reason,
            ]);

        return Inertia::render('Personal/Contributions/Index', [
            'contributions' => $items,
            'teams' => $teams,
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
        ]);
    }

    private function contributionCurrency(TeamContribution $contribution): string
    {
        $role = $contribution->entry_mode === TeamContributionEntryMode::MemberPersonal
            ? FinanceOperationTransactionRole::PersonalOutflow
            : FinanceOperationTransactionRole::TeamInflow;
        $transaction = $contribution->operation?->transactionLinks->firstWhere('role', $role)?->transaction;

        return $transaction ? (strtoupper(trim((string) app(TransactionCurrencyReader::class)->resolve($transaction))) ?: 'UNKNOWN') : 'UNKNOWN';
    }

    public function store(StorePersonalContributionRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $team = FinanceScope::query()->findOrFail($data['team_id']);

        $this->contributions->submitFromPersonal($request->user(), $team, $data);

        return back()->with('success', __('lang.team_contribution_submitted'));
    }
}
