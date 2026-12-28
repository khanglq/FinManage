<?php

namespace App\Http\Controllers\Teams;

use App\Http\Controllers\Controller;
use App\Contracts\Auth\PermissionProvider;
use App\Http\Requests\Teams\UpdateTeamContributionSettingRequest;
use App\Finance\FinanceContext;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Services\Auth\CategoryScopeService;
use App\Services\Teams\TeamContributionSettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TeamContributionSettingController extends Controller
{
    public function index(Request $request, FinanceScope $team, TeamContributionSettingService $settings): Response
    {
        $lifecycleService = app(\App\Services\Teams\TeamLifecycleService::class);
        $isOwner = config('finmanage.team_lifecycle_enabled', false)
            && (int) $team->owner_user_id === (int) $request->user()->id
            && $request->user()->status === 'active';
        $lifecycle = $isOwner ? ['canManage' => true, 'version' => $lifecycleService->version($team),
            'blockers' => $team->status === 'active' ? $lifecycleService->blockers($team) : []]
            : ['canManage' => false, 'version' => null, 'blockers' => []];
        $canManage = app(PermissionProvider::class)->canInScope($request->user(), $team, 'teams.contributions.settings.manage');
        if (! $canManage) {
            if (! $isOwner) app(\App\Services\Scopes\TimezoneChangePreview::class)->assertAuthorized($team, $request->user());

            return Inertia::render('Teams/Settings', [
                'team' => $team->only(['id', 'name', 'code', 'status']),
                'settings' => [], 'accounts' => [], 'subCategories' => [], 'canManageContributions' => false, 'lifecycle' => $lifecycle,
            ]);
        }
        $allowedIds = app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::team($team))->allowedSubCategoryIds();
        $current = $settings->settingsFor($team);

        return Inertia::render('Teams/Settings', [
            'canManageContributions' => true,
            'lifecycle' => $lifecycle,
            'team' => $team->only(['id', 'name', 'code', 'status']),
            'settings' => [
                'default_contribution_account_id' => $current?->default_contribution_account_id,
                'default_contribution_sub_category_id' => in_array((int) $current?->default_contribution_sub_category_id, $allowedIds, true)
                    ? $current?->default_contribution_sub_category_id : null,
            ],
            'accounts' => Account::query()->where('finance_scope_id', $team->id)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name']),
            'subCategories' => SubCategory::query()->where('finance_scope_id', $team->id)->whereIn('id', $allowedIds)
                ->where('is_active', true)->whereHas('category', fn ($query) => $query->where('type', 'income')->where('is_active', true))
                ->with('category:id,name')->orderBy('name')->get(['id', 'category_id', 'name']),
        ]);
    }

    public function update(
        UpdateTeamContributionSettingRequest $request,
        FinanceScope $team,
        TeamContributionSettingService $settings,
    ): RedirectResponse {
        $settings->update(
            $team,
            $request->user(),
            (int) $request->validated('default_contribution_account_id'),
            (int) $request->validated('default_contribution_sub_category_id'),
        );

        return back()->with('success', __('lang.team_contribution_settings_updated'));
    }
}
