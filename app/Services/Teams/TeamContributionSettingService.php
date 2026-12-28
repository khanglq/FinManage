<?php

namespace App\Services\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Contracts\Scopes\ScopeCapabilityResolver;
use App\Enums\ScopeCapability;
use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\SubCategory;
use App\Models\TeamFinanceSetting;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TeamContributionSettingService
{
    public function __construct(
        private readonly PermissionProvider $permissions,
        private readonly ScopeCapabilityResolver $capabilities,
    ) {}

    public function update(FinanceScope $team, User $actor, int $accountId, int $subCategoryId): TeamFinanceSetting
    {
        return app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($team, $actor, $accountId, $subCategoryId): TeamFinanceSetting {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            $this->capabilities->assertSupports($team, ScopeCapability::MemberContribution);
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($actor, (int) $team->id, 'default_contribution_sub_category_id');
            $membership = FinanceScopeMember::query()->where('finance_scope_id', $team->id)
                ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->first();
            abort_unless($membership, 403);
            abort_unless(User::query()->whereKey($actor->id)->where('status', 'active')->exists(), 403);
            abort_unless($this->permissions->canInScope($actor, $team, 'teams.contributions.settings.manage'), 403);
            abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $team, 'teams.contributions.settings.manage'), 403);
            if ($team->status !== 'active') {
                throw ValidationException::withMessages(['team' => __('lang.team_contribution_team_inactive')]);
            }

            $guard->lockMasters([$accountId], [$subCategoryId], $grants);
            app(CategoryScopeService::class)->assertAllowsSubCategory($actor, $subCategoryId, FinanceContext::team($team), 'default_contribution_sub_category_id');

            $account = Account::query()->where('finance_scope_id', $team->id)
                ->where('is_active', true)->lockForUpdate()->find($accountId);
            if (! $account) {
                throw ValidationException::withMessages(['default_contribution_account_id' => __('lang.team_contribution_account_invalid')]);
            }
            $subCategory = SubCategory::query()->where('finance_scope_id', $team->id)
                ->where('is_active', true)->lockForUpdate()->find($subCategoryId);
            $category = $subCategory ? Category::query()->whereKey($subCategory->category_id)
                ->where('finance_scope_id', $team->id)->where('is_active', true)
                ->where('type', TransactionType::Income->value)->lockForUpdate()->first() : null;
            if (! $subCategory || ! $category || ! $this->isUsableLeaf($subCategory)) {
                throw ValidationException::withMessages(['default_contribution_sub_category_id' => __('lang.team_contribution_sub_category_invalid')]);
            }

            return TeamFinanceSetting::query()->updateOrCreate(
                ['finance_scope_id' => $team->id],
                [
                    'default_contribution_account_id' => $account->id,
                    'default_contribution_sub_category_id' => $subCategory->id,
                    'updated_by_user_id' => $actor->id,
                ],
            );
        });
    }

    public function settingsFor(FinanceScope $team): ?TeamFinanceSetting
    {
        return TeamFinanceSetting::query()
            ->where('finance_scope_id', $team->id)
            ->with(['defaultContributionAccount', 'defaultContributionSubCategory.category'])
            ->first();
    }

    public function readyForContribution(FinanceScope $team): bool
    {
        $settings = $this->settingsFor($team);

        if ($settings === null) {
            return false;
        }

        return $this->isValidContributionAccount($team, (int) $settings->default_contribution_account_id)
            && $this->isValidContributionSubCategory($team, (int) $settings->default_contribution_sub_category_id);
    }

    public function hasIndependentReviewer(FinanceScope $team, User $initiator): bool
    {
        $leafId = (int) TeamFinanceSetting::query()->where('finance_scope_id', $team->id)->value('default_contribution_sub_category_id');
        if ($leafId <= 0) {
            return false;
        }
        $query = FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('user_id', '!=', $initiator->id)
            ->where('status', 'active')
            ->orderBy('user_id');
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        foreach ($query->get() as $membership) {
            $userQuery = User::query()->whereKey($membership->user_id)->where('status', 'active');
            if (DB::transactionLevel() > 0) {
                $userQuery->lockForUpdate();
            }
            $reviewer = $userQuery->first();
            if (! $reviewer || ! $this->permissions->canInScope($reviewer, $team, 'teams.contributions.confirm')) {
                continue;
            }
            if (DB::transactionLevel() > 0) {
                $guard = app(ImportAuthorizationSnapshotGuard::class);
                $grants = $guard->lockAndVerify($reviewer, (int) $team->id, 'team_id');
                $guard->lockMasters([], [$leafId], $grants);
                if (! app(ScopedPermissionReadLock::class)->allows($reviewer, $team, 'teams.contributions.confirm')) {
                    continue;
                }
            }
            if (app(CategoryScopeService::class)->allowsSubCategory($reviewer, $leafId, FinanceContext::team($team))) {
                return true;
            }
        }

        return false;
    }

    public function defaultsForContribution(FinanceScope $team): TeamFinanceSetting
    {
        $settings = $this->settingsFor($team);

        if ($settings === null || ! $this->readyForContribution($team)) {
            throw ValidationException::withMessages([
                'team' => __('lang.team_contribution_settings_not_ready'),
            ]);
        }

        return $settings;
    }

    /** Call inside a transaction after locking the team. */
    public function lockDefaultsForContribution(FinanceScope $team): TeamFinanceSetting
    {
        $settings = TeamFinanceSetting::query()->where('finance_scope_id', $team->id)->lockForUpdate()->first();
        if (! $settings) {
            throw ValidationException::withMessages(['team_id' => __('lang.team_contribution_settings_not_ready')]);
        }

        $account = Account::query()->where('finance_scope_id', $team->id)->where('is_active', true)
            ->lockForUpdate()->find($settings->default_contribution_account_id);
        $leaf = SubCategory::query()->where('finance_scope_id', $team->id)->where('is_active', true)
            ->lockForUpdate()->find($settings->default_contribution_sub_category_id);
        $category = $leaf ? Category::query()->whereKey($leaf->category_id)->where('finance_scope_id', $team->id)
            ->where('is_active', true)->where('type', TransactionType::Income->value)->lockForUpdate()->first() : null;
        if (! $account || ! $leaf || ! $category || ! $this->isUsableLeaf($leaf)) {
            throw ValidationException::withMessages(['team_id' => __('lang.team_contribution_settings_not_ready')]);
        }

        $settings->setRelation('defaultContributionAccount', $account);
        $settings->setRelation('defaultContributionSubCategory', $leaf);

        return $settings;
    }

    /** @return array{Account, SubCategory} Call inside a transaction after locking the team. */
    public function lockContributionDestinations(FinanceScope $team, int $accountId, int $subCategoryId): array
    {
        $account = Account::query()->where('finance_scope_id', $team->id)->where('is_active', true)
            ->lockForUpdate()->find($accountId);
        if (! $account) {
            throw ValidationException::withMessages(['team_account_id' => __('lang.team_contribution_account_invalid')]);
        }

        $leaf = SubCategory::query()->where('finance_scope_id', $team->id)->where('is_active', true)
            ->lockForUpdate()->find($subCategoryId);
        $category = $leaf ? Category::query()->whereKey($leaf->category_id)->where('finance_scope_id', $team->id)
            ->where('is_active', true)->where('type', TransactionType::Income->value)->lockForUpdate()->first() : null;
        if (! $leaf || ! $category || ! $this->isUsableLeaf($leaf)) {
            throw ValidationException::withMessages(['team_sub_category_id' => __('lang.team_contribution_sub_category_invalid')]);
        }

        return [$account, $leaf];
    }

    public function resolveContributionAccount(FinanceScope $team, int $accountId): Account
    {
        $account = Account::query()
            ->where('finance_scope_id', $team->id)
            ->where('is_active', true)
            ->find($accountId);

        if (! $account) {
            throw ValidationException::withMessages([
                'default_contribution_account_id' => __('lang.team_contribution_account_invalid'),
            ]);
        }

        return $account;
    }

    public function resolveContributionSubCategory(FinanceScope $team, int $subCategoryId): SubCategory
    {
        $subCategory = SubCategory::query()
            ->where('finance_scope_id', $team->id)
            ->where('is_active', true)
            ->whereHas('category', function ($query) use ($team): void {
                $query->where('finance_scope_id', $team->id)->where('type', TransactionType::Income->value)
                    ->where('is_active', true);
            })
            ->find($subCategoryId);

        if (! $subCategory || ! $this->isUsableLeaf($subCategory)) {
            throw ValidationException::withMessages([
                'default_contribution_sub_category_id' => __('lang.team_contribution_sub_category_invalid'),
            ]);
        }

        return $subCategory;
    }

    private function isValidContributionAccount(FinanceScope $team, int $accountId): bool
    {
        return Account::query()
            ->where('finance_scope_id', $team->id)
            ->where('is_active', true)
            ->whereKey($accountId)
            ->exists();
    }

    private function isValidContributionSubCategory(FinanceScope $team, int $subCategoryId): bool
    {
        $leaf = SubCategory::query()
            ->where('finance_scope_id', $team->id)
            ->where('is_active', true)
            ->whereHas('category', function ($query) use ($team): void {
                $query->where('finance_scope_id', $team->id)->where('type', TransactionType::Income->value)
                    ->where('is_active', true);
            })
            ->find($subCategoryId);

        return $leaf !== null && $this->isUsableLeaf($leaf);
    }

    private function ancestorsAreActive(SubCategory $leaf): bool
    {
        $query = $leaf->ancestors()->withTrashed();
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        return ! $query->get()->contains(fn (SubCategory $ancestor): bool => ! $ancestor->is_active || $ancestor->trashed());
    }

    private function isUsableLeaf(SubCategory $leaf): bool
    {
        return ! $leaf->children()->exists() && $this->ancestorsAreActive($leaf);
    }
}
