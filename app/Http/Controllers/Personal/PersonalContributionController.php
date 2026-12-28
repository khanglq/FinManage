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
use App\Services\Scopes\BusinessTimezone;
use App\Services\Scopes\LocalDateAnchor;
use Carbon\CarbonImmutable;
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
        return $this->personalReadSnapshot($request,
            fn (FinanceScope $scope): Response => $this->listing($request, $scope),
            visibleLinkedScopeIds: fn (): array => $this->visibleTeamIds($request));
    }

    private function visibleTeamIds(Request $request): array
    {
        $user = $request->user();
        $eligible = $this->eligibleTeams($request)->pluck('id');
        return $eligible->merge(TeamContribution::query()->where('contributor_user_id', $user->id)
            ->pluck('finance_scope_id'))->unique()->values()->all();
    }

    private function eligibleTeams(Request $request): \Illuminate\Support\Collection
    {
        $user = $request->user();
        return FinanceScopeMember::query()->where('user_id', $user->id)->where('status', 'active')->orderBy('finance_scope_id')
            ->with('financeScope')->get()->pluck('financeScope')
            ->filter(function (?FinanceScope $team) use ($user): bool {
                if (! $team || (string) $team->status !== 'active'
                    || ! $this->permissions->canInScope($user, $team, 'teams.contributions.create')) return false;
                $active = FinanceScopeMember::query()->where('finance_scope_id', $team->id)
                    ->where('user_id', $user->id)->where('status', 'active')->lockForUpdate()->exists();

                return $active && app(\App\Infrastructure\Auth\ScopedPermissionReadLock::class)
                    ->allows($user, $team, 'teams.contributions.create');
            })->values();
    }

    private function listing(Request $request, FinanceScope $personalScope): Response
    {
        $user = $request->user();
        $teams = $this->eligibleTeams($request)
            ->map(function (FinanceScope $team) use ($user): array {
                $configured = $this->settings->readyForContribution($team);
                $hasReviewer = $configured && $this->settings->hasIndependentReviewer($team, $user);

                return [
                    'id' => $team->id,
                    'name' => $team->name,
                    'settings_version' => (int) $team->settings_version,
                    'is_ready' => $configured && $hasReviewer,
                    'needs_setup' => ! $configured,
                    'missing_reviewer' => $configured && ! $hasReviewer,
                ];
            })
            ->values();

        $items = TeamContribution::query()
            ->where('contributor_user_id', $user->id)
            ->with(['operation.transactionLinks.transaction.account', 'team:id,name,business_timezone,metadata', 'contributedAtAnchor'])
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
                'amount' => $contribution->entry_mode === TeamContributionEntryMode::MemberPersonal
                    ? $this->contributionTransaction($contribution)?->amount
                    : $contribution->amount,
                'currency' => $this->contributionCurrency($contribution),
                'entry_mode' => $contribution->entry_mode->value,
                'status' => $contribution->operation->status->value,
                'contributed_at' => $this->contributionDateInPersonalScope($contribution, $personalScope),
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

    private function contributionDateInPersonalScope(TeamContribution $contribution, FinanceScope $personalScope): string
    {
        $zone = $personalScope->business_timezone;
        if (! is_string($zone) || ! app(BusinessTimezone::class)->valid($zone)) {
            abort(409, __('lang.business_timezone_unknown'));
        }
        $anchor = $contribution->contributedAtAnchor;
        if ($anchor) {
            abort_unless((int) $anchor->scope_id === (int) $contribution->finance_scope_id, 409);
            $instant = CarbonImmutable::parse($anchor->instant_utc, 'UTC');
        } else {
            $team = $contribution->team;
            if (! $team || ! app(BusinessTimezone::class)->hasVerifiedLegacySource($team) || ! $contribution->contributed_at) {
                abort(409, __('lang.business_timezone_unknown'));
            }
            try {
                $instant = CarbonImmutable::instance(LocalDateAnchor::fromDate(
                    $contribution->contributed_at->toDateString(), $team->business_timezone,
                )->utc());
            } catch (\InvalidArgumentException) {
                abort(409, __('lang.business_timezone_unknown'));
            }
        }

        return $instant->setTimezone($zone)->toDateString();
    }

    private function contributionCurrency(TeamContribution $contribution): string
    {
        $transaction = $this->contributionTransaction($contribution);

        return $transaction ? (strtoupper(trim((string) app(TransactionCurrencyReader::class)->resolve($transaction))) ?: 'UNKNOWN') : 'UNKNOWN';
    }

    private function contributionTransaction(TeamContribution $contribution): ?\App\Models\Transaction
    {
        $role = $contribution->entry_mode === TeamContributionEntryMode::MemberPersonal
            ? FinanceOperationTransactionRole::PersonalOutflow
            : FinanceOperationTransactionRole::TeamInflow;

        return $contribution->operation?->transactionLinks->firstWhere('role', $role)?->transaction;
    }

    public function store(StorePersonalContributionRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $team = FinanceScope::query()->findOrFail($data['team_id']);

        $this->contributions->submitFromPersonal($request->user(), $team, $data);

        return back()->with('success', __('lang.team_contribution_submitted'));
    }
}
