<?php

namespace App\Http\Controllers\Teams;

use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Teams\Concerns\ReadsTeamSnapshot;
use App\Http\Requests\Teams\RecordTeamContributionRequest;
use App\Http\Requests\Teams\RejectTeamContributionRequest;
use App\Models\Account;
use App\Models\FinanceOperation;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\SubCategory;
use App\Models\TeamContribution;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Teams\TeamContributionService;
use App\Services\Teams\TeamContributionSettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TeamContributionController extends Controller
{
    use ReadsTeamSnapshot;
    public function __construct(
        private readonly TeamContributionService $contributions,
        private readonly TeamContributionSettingService $settings,
    ) {}

    public function index(Request $request, FinanceScope $team): Response
    {
        return $this->teamReadSnapshot($request, $team, 'teams.contributions.view', fn (FinanceScope $current): Response => $this->listing($request, $current));
    }

    private function listing(Request $request, FinanceScope $team): Response
    {
        $user = $request->user();
        $canRecord = $team->status === 'active' && $user->can('teams.contributions.record');
        $canConfirm = $team->status === 'active' && $user->can('teams.contributions.confirm');
        $canViewAccounts = $user->can('accounts.view');
        $canManageSettings = $team->status === 'active' && $user->can('teams.contributions.settings.manage');
        $canOverrideDimensions = $canRecord
            && $user->can('accounts.view')
            && $user->can('categories.view');
        $settings = $this->settings->settingsFor($team);
        $categoryScope = app(CategoryScopeService::class)->includingArchived();
        $context = FinanceContext::team($team);
        $allowedIds = $categoryScope->forUser($user, $context)->allowedSubCategoryIds();
        $canSeeDefaultCategory = $settings?->default_contribution_sub_category_id
            && in_array((int) $settings->default_contribution_sub_category_id, $allowedIds, true);

        $items = TeamContribution::query()
            ->where('finance_scope_id', $team->id)
            ->whereHas('operation.teamInflowLink.transaction', fn ($query) => $categoryScope->applyToTransactions($query, $user, $context))
            ->with([
                'contributor:id,name,email',
                'operation.teamInflowLink.transaction.account:id,name,currency',
                'operation.teamInflowLink.transaction.subCategory:id,category_id,name',
                'operation.teamInflowLink.transaction.subCategory.category:id,name',
            ])
            ->latest('contributed_at')
            ->latest('id')
            ->paginate(20)
            ->withQueryString()
            ->through(function (TeamContribution $contribution) use ($canConfirm, $canViewAccounts, $user): array {
                $operation = $contribution->operation;
                $teamTransaction = $operation->teamInflowLink?->transaction;

                return [
                    'id' => $operation->id,
                    'contributor' => [
                        'id' => $contribution->contributor?->id,
                        'name' => $contribution->contributor?->name,
                        'email' => $contribution->contributor?->email,
                    ],
                    'amount' => $contribution->amount,
                    'currency' => $teamTransaction ? (strtoupper(trim((string) app(TransactionCurrencyReader::class)->resolve($teamTransaction))) ?: 'UNKNOWN') : 'UNKNOWN',
                    'entry_mode' => $contribution->entry_mode->value,
                    'status' => $operation->status->value,
                    'contributed_at' => $contribution->contributed_at?->toDateString(),
                    'reference' => $operation->reference,
                    'rejection_reason' => $operation->rejection_reason,
                    'team_account' => $canViewAccounts ? $teamTransaction?->account?->only(['id', 'name']) : null,
                    'team_sub_category' => $teamTransaction?->subCategory ? [
                        'id' => $teamTransaction->subCategory->id,
                        'name' => $teamTransaction->subCategory->name,
                        'category_name' => $teamTransaction->subCategory->category?->name,
                    ] : null,
                    'can_confirm' => $canConfirm && (int) $contribution->contributor_user_id !== (int) $user->id
                        && $operation->status->value === 'pending_confirmation',
                ];
            });

        return Inertia::render('Teams/Contributions/Index', [
            'team' => ['id' => $team->id, 'name' => $team->name, 'code' => $team->code],
            'contributions' => $items,
            'settings' => [
                'is_ready' => $this->settings->readyForContribution($team),
                'default_contribution_account_id' => $canViewAccounts ? $settings?->default_contribution_account_id : null,
                'default_contribution_account_name' => $canViewAccounts ? $settings?->defaultContributionAccount?->name : null,
                'default_contribution_sub_category_id' => $canSeeDefaultCategory ? $settings?->default_contribution_sub_category_id : null,
                'default_contribution_sub_category_name' => $canSeeDefaultCategory ? $settings?->defaultContributionSubCategory?->name : null,
            ],
            'members' => $canRecord
                ? FinanceScopeMember::query()
                    ->where('finance_scope_id', $team->id)
                    ->where('status', 'active')
                    ->with('user:id,name,email')
                    ->orderBy('user_id')
                    ->get()
                    ->map(fn (FinanceScopeMember $membership): array => [
                        'id' => $membership->user?->id,
                        'name' => $membership->user?->name,
                        'email' => $membership->user?->email,
                    ])
                    ->values()
                : [],
            'team_accounts' => $canOverrideDimensions
                ? Account::query()
                    ->where('finance_scope_id', $team->id)
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get(['id', 'name', 'currency'])
                : [],
            'team_income_sub_categories' => $canOverrideDimensions
                ? SubCategory::query()
                    ->where('finance_scope_id', $team->id)
                    ->whereIn('id', $allowedIds)
                    ->where('is_active', true)
                    ->whereHas('category', fn ($query) => $query->where('type', 'income')->where('is_active', true))
                    ->with('category:id,name')
                    ->orderBy('name')
                    ->get(['id', 'category_id', 'name'])
                : [],
            'setting_accounts' => $canManageSettings
                ? Account::query()
                    ->where('finance_scope_id', $team->id)
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get(['id', 'name'])
                : [],
            'setting_income_sub_categories' => $canManageSettings
                ? SubCategory::query()
                    ->where('finance_scope_id', $team->id)
                    ->whereIn('id', $allowedIds)
                    ->where('is_active', true)
                    ->whereHas('category', fn ($query) => $query->where('type', 'income')->where('is_active', true))
                    ->with('category:id,name')
                    ->orderBy('name')
                    ->get(['id', 'category_id', 'name'])
                : [],
            'can_record' => $canRecord,
            'can_confirm' => $canConfirm,
            'can_manage_settings' => $canManageSettings,
            'can_override_dimensions' => $canOverrideDimensions,
        ]);
    }

    public function dateResolution(Request $request, FinanceScope $team): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i:s'],
            'scope_settings_version' => ['required', 'integer', 'min:0']]);
        return response()->json($this->contributions->recordedDateResolution($request->user(), $team, $data['date'], $data['time'], $data['scope_settings_version']));
    }

    public function record(
        RecordTeamContributionRequest $request,
        FinanceScope $team,
    ): RedirectResponse {
        $this->contributions->recordByTeam($request->user(), $team, $request->validated());

        return back()->with('success', __('lang.team_contribution_recorded'));
    }

    public function confirm(
        Request $request,
        FinanceScope $team,
        FinanceOperation $operation,
    ): RedirectResponse {
        $this->contributions->confirm($request->user(), $team, $operation);

        return back()->with('success', __('lang.team_contribution_confirmed'));
    }

    public function reject(
        RejectTeamContributionRequest $request,
        FinanceScope $team,
        FinanceOperation $operation,
    ): RedirectResponse {
        $this->contributions->reject(
            $request->user(),
            $team,
            $operation,
            $request->validated('reason'),
        );

        return back()->with('success', __('lang.team_contribution_rejected'));
    }
}
