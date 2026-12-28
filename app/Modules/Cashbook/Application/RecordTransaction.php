<?php

namespace App\Modules\Cashbook\Application;

use App\Actions\Transactions\SettleScheduledTransaction;
use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\MoneyAmountPrecision;
use App\Services\Finance\OperationLegGuard;
use App\Services\Finance\TransactionStateGuard;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Projects\ProjectAccessService;
use App\Services\Projects\ProjectMemberAccessGuard;
use App\Services\Projects\ProjectScopeWriteLock;
use App\Services\Scopes\ScopeAccessService;
use App\Services\TransactionReceiptService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordTransaction
{
    public function voidProjectTransaction(User $actor, Project $project, Transaction $transaction): void
    {
        DB::transaction(function () use ($actor, $project, $transaction): void {
            $transaction = $this->lockProjectTransaction($actor, $project, $transaction, 'transactions.delete');
            app(OperationLegGuard::class)->assertOrdinaryTransaction($transaction);
            app(TransactionStateGuard::class)->assertOrdinaryVoid($transaction);
            $transaction->delete();
        });
    }

    public function detachProjectReceipt(User $actor, Project $project, Transaction $transaction): void
    {
        DB::transaction(function () use ($actor, $project, $transaction): void {
            $transaction = $this->lockProjectTransaction($actor, $project, $transaction, 'transactions.update');
            app(TransactionReceiptService::class)->delete($transaction);
        });
    }

    private function lockProjectTransaction(User $actor, Project $project, Transaction $transaction, string $permission): Transaction
    {
        [$project, $scope] = app(ProjectScopeWriteLock::class)->acquire($project);
        app(ProjectMemberAccessGuard::class)->assertActiveScope($scope);
        $guard = app(ImportAuthorizationSnapshotGuard::class);
        $grants = $guard->lockAndVerify($actor, (int) $scope->id, 'transaction');
        $activeMember = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
            ->where('user_id', $actor->id)->where('status', 'active')->exists();
        abort_unless($activeMember && app(ProjectAccessService::class)->canAccess($actor, $project)
            && app(PermissionProvider::class)->canInScope($actor, $scope, $permission)
            && app(ScopedPermissionReadLock::class)->allows($actor, $scope, $permission), 403);
        $transaction = Transaction::query()->where('project_id', $project->id)
            ->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($transaction->id);
        $leaves = array_map('intval', array_values(array_filter([
            $transaction->sub_category_id,
        ])));
        $guard->lockMasters([], $leaves, $grants);
        app(CategoryScopeService::class)->authorizeTransaction($actor, $transaction, FinanceContext::project($project));

        return $transaction;
    }

    public function voidTransaction(User $actor, FinanceScope $organization, Transaction $transaction): void
    {
        DB::transaction(function () use ($actor, $organization, $transaction): void {
            $transaction = $this->lockOrganizationTransaction($actor, $organization, $transaction, 'transactions.delete');
            app(OperationLegGuard::class)->assertOrdinaryTransaction($transaction);
            app(TransactionStateGuard::class)->assertOrdinaryVoid($transaction);
            $transaction->delete();
        });
    }

    public function detachReceipt(User $actor, FinanceScope $organization, Transaction $transaction): void
    {
        DB::transaction(function () use ($actor, $organization, $transaction): void {
            $transaction = $this->lockOrganizationTransaction($actor, $organization, $transaction, 'transactions.update');
            app(TransactionReceiptService::class)->delete($transaction);
        });
    }

    private function lockOrganizationTransaction(User $actor, FinanceScope $organization, Transaction $transaction, string $permission): Transaction
    {
        $organization = FinanceScope::query()->lockForUpdate()->findOrFail($organization->id);
        $this->authorize($actor, $organization, $permission);
        $guard = app(ImportAuthorizationSnapshotGuard::class);
        $grants = $guard->lockAndVerify($actor, (int) $organization->id, 'transaction');
        abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $organization, $permission), 403);
        $transaction = Transaction::query()->where('finance_scope_id', $organization->id)
            ->whereNull('project_id')->lockForUpdate()->findOrFail($transaction->id);
        $guard->lockMasters([], [(int) $transaction->sub_category_id], $grants);
        app(CategoryScopeService::class)->authorizeTransaction($actor, $transaction, FinanceContext::organization($organization));

        return $transaction;
    }

    public function pay(User $actor, FinanceScope $organization, Transaction $transaction, ?int $accountId = null, ?string $paymentDate = null, mixed $expectedSettingsVersion = null, bool $checkSettingsVersion = false, array $dateResolutions = []): Transaction
    {
        return DB::transaction(function () use ($actor, $organization, $transaction, $accountId, $paymentDate, $expectedSettingsVersion, $checkSettingsVersion, $dateResolutions): Transaction {
            $organization = FinanceScope::query()->lockForUpdate()->findOrFail($organization->id);
            $this->authorize($actor, $organization, 'transactions.pay');
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($actor, (int) $organization->id, 'transaction');
            abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $organization, 'transactions.pay'), 403);
            $transaction = Transaction::query()->where('finance_scope_id', $organization->id)
                ->whereNull('project_id')->lockForUpdate()->findOrFail($transaction->id);
            $chosen = (int) ($accountId ?? $transaction->schedule_paid_account_id ?? $transaction->account_id);
            $guard->lockMasters([$chosen], [(int) $transaction->sub_category_id], $grants);
            app(CategoryScopeService::class)->authorizeTransaction($actor, $transaction, FinanceContext::organization($organization));

            return app(SettleScheduledTransaction::class)->handle($transaction,
                Account::query()->where('finance_scope_id', $organization->id), $accountId, $paymentDate, $expectedSettingsVersion, $checkSettingsVersion, $dateResolutions);
        });
    }

    public function handleProject(User $actor, Project $project, array $data, ?Transaction $existing = null, mixed $expectedSettingsVersion = null, bool $checkSettingsVersion = false): Transaction
    {
        return DB::transaction(function () use ($actor, $project, $data, $existing, $expectedSettingsVersion, $checkSettingsVersion): Transaction {
            [$project, $scope] = app(ProjectScopeWriteLock::class)->acquire($project);
            app(ProjectMemberAccessGuard::class)->assertActiveScope($scope);
            $permission = $existing ? 'transactions.update' : 'transactions.create';
            $activeMember = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $actor->id)->where('status', 'active')->exists();
            abort_unless(app(ProjectAccessService::class)->canAccess($actor, $project)
                && $activeMember && app(PermissionProvider::class)->canInScope($actor, $scope, $permission), 403);
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($actor, (int) $scope->id, 'sub_category_id');
            abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $scope, $permission), 403);
            if ($checkSettingsVersion) app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)
                ->assertCurrent((int) $scope->id, $expectedSettingsVersion);
            if ($existing) {
                $existing = Transaction::query()->where('project_id', $project->id)
                    ->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($existing->id);
                app(CategoryScopeService::class)->authorizeTransaction($actor, $existing, FinanceContext::project($project));
                app(OperationLegGuard::class)->assertOrdinaryTransaction($existing);
                app(TransactionStateGuard::class)->assertOrdinaryEdit($existing, TransactionType::from($data['type']));
            }
            if (empty($data['sub_category_id'])) {
                throw ValidationException::withMessages(['sub_category_id' => __('lang.project_local_category_required')]);
            }
            foreach (['global_sub_category_id', 'project_sub_category_id'] as $field) {
                if (! empty($data[$field])) {
                    throw ValidationException::withMessages([$field => __('validation.prohibited', ['attribute' => $field])]);
                }
            }
            $leafIds = array_filter([
                $data['sub_category_id'] ?? null,
                $existing?->sub_category_id,
            ]);
            $guard->lockMasters([(int) $data['account_id']], array_map('intval', array_values($leafIds)), $grants);
            $account = Account::query()->where('project_id', $project->id)->where('finance_scope_id', $scope->id)
                ->where('is_active', true)->lockForUpdate()->find($data['account_id']);
            if (! $account || ! $account->currency) {
                throw ValidationException::withMessages(['account_id' => __('validation.exists', ['attribute' => 'account_id'])]);
            }
            $leaf = SubCategory::query()->where('finance_scope_id', $scope->id)->where('is_active', true)
                ->lockForUpdate()->find($data['sub_category_id']);
            $type = TransactionType::from($data['type']);
            $categoryType = str_contains($type->value, 'income') ? 'income' : 'expense';
            $category = $leaf ? Category::query()->where('finance_scope_id', $scope->id)->where('is_active', true)
                ->where('type', $categoryType)->lockForUpdate()->find($leaf->category_id) : null;
            if (! $leaf || ! $category || $leaf->children()->exists()
                || $leaf->ancestors()->withTrashed()
                    ->where(fn ($query) => $query->where('is_active', false)->orWhereNotNull('deleted_at'))->exists()) {
                throw ValidationException::withMessages(['sub_category_id' => __('lang.sub_category_out_of_scope')]);
            }
            app(CategoryScopeService::class)->assertAllowsProjectSubCategory(
                $actor, FinanceContext::project($project), $leaf->id, 'sub_category_id',
            );
            app(MoneyAmountPrecision::class)->assertAllowed($data['amount'], $account->currency);
            app(MoneyAmountPrecision::class)->assertCompatibleAccount($existing, $account);
            $attributes = [
                ...Arr::only($data, ['type', 'name', 'amount', 'transaction_date', 'due_date', 'reference', 'description']),
                'finance_scope_id' => $scope->id,
                'project_id' => $project->id,
                'account_id' => $account->id,
                'sub_category_id' => $leaf->id,
                'transaction_date' => $type->isUpcoming() ? null : $data['transaction_date'],
                'status' => $type->isUpcoming() ? 'upcoming' : 'settled',
            ];
            if ($existing) {
                $existing->chooseDateResolutions($data['date_resolutions'] ?? [])->update($attributes);
                $transaction = $existing->refresh();
            } else {
                $transaction = Transaction::recordForCurrency(
                    $data['expected_account_currency'] ?? $account->currency,
                    [...$attributes, 'created_by_user_id' => $actor->id],
                    $data['date_resolutions'] ?? [],
                );
            }

            return app(TransactionReceiptService::class)->store($transaction, $data['receipt'] ?? null);
        });
    }

    public function authorize(User $actor, FinanceScope $organization, string $permission = 'transactions.create'): void
    {
        abort_unless($organization->type === FinanceScopeType::Organization && $organization->status === 'active', 404);
        $permissions = app(PermissionProvider::class);
        $activeMember = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
            ->where('user_id', $actor->id)->where('status', 'active')->exists();
        $allowed = $activeMember && $permissions->canInScope($actor, $organization, $permission);
        abort_unless(app(ScopeAccessService::class)->canAccess($actor, $organization) && $allowed, 403);
    }

    public function handle(User $actor, FinanceScope $organization, array $data, ?Transaction $existing = null, mixed $expectedSettingsVersion = null, bool $checkSettingsVersion = false): Transaction
    {
        return DB::transaction(function () use ($actor, $organization, $data, $existing, $expectedSettingsVersion, $checkSettingsVersion): Transaction {
            $organization = FinanceScope::query()->lockForUpdate()->findOrFail($organization->id);
            $permission = $existing ? 'transactions.update' : 'transactions.create';
            $this->authorize($actor, $organization, $permission);
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($actor, (int) $organization->id, 'sub_category_id');
            $permissionLock = app(ScopedPermissionReadLock::class);
            $scopeAllowed = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
                ->where('user_id', $actor->id)->where('status', 'active')->exists()
                && $permissionLock->allows($actor, $organization, $permission);
            abort_unless($scopeAllowed, 403);
            if ($checkSettingsVersion) app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)
                ->assertCurrent((int) $organization->id, $expectedSettingsVersion);
            if ($existing) {
                $existing = Transaction::query()->where('finance_scope_id', $organization->id)
                    ->whereNull('project_id')->lockForUpdate()->findOrFail($existing->id);
                app(CategoryScopeService::class)->authorizeTransaction($actor, $existing, FinanceContext::organization($organization));
                app(OperationLegGuard::class)->assertOrdinaryTransaction($existing);
                app(TransactionStateGuard::class)->assertOrdinaryEdit($existing, TransactionType::from($data['type']));
            }
            $leaves = array_filter([$data['sub_category_id'], $existing?->sub_category_id]);
            $guard->lockMasters([(int) $data['account_id']], array_map('intval', array_values($leaves)), $grants);
            $account = Account::query()->where('finance_scope_id', $organization->id)
                ->where('is_active', true)->lockForUpdate()->find($data['account_id']);
            if (! $account || ! $account->currency) {
                throw ValidationException::withMessages(['account_id' => __('validation.exists', ['attribute' => 'account_id'])]);
            }
            $leaf = SubCategory::query()->where('finance_scope_id', $organization->id)
                ->where('is_active', true)->lockForUpdate()->find($data['sub_category_id']);
            $type = TransactionType::from($data['type']);
            $categoryType = str_contains($type->value, 'income') ? 'income' : 'expense';
            $category = $leaf ? Category::query()->where('finance_scope_id', $organization->id)
                ->where('is_active', true)->where('type', $categoryType)
                ->lockForUpdate()->find($leaf->category_id) : null;
            if (! $leaf || ! $category || $leaf->children()->exists()
                || $leaf->ancestors()->withTrashed()
                    ->where(fn ($query) => $query->where('is_active', false)->orWhereNotNull('deleted_at'))->exists()) {
                throw ValidationException::withMessages(['sub_category_id' => __('lang.sub_category_out_of_scope')]);
            }
            app(CategoryScopeService::class)->assertAllowsSubCategory(
                $actor, $leaf->id, FinanceContext::organization($organization), 'sub_category_id',
            );
            app(MoneyAmountPrecision::class)->assertAllowed($data['amount'], $account->currency);
            app(MoneyAmountPrecision::class)->assertCompatibleAccount($existing, $account);

            $attributes = [
                ...Arr::only($data, ['account_id', 'type', 'name', 'amount', 'transaction_date', 'due_date', 'reference', 'description']),
                'finance_scope_id' => $organization->id,
                'project_id' => null,
                'sub_category_id' => $leaf->id,
                'transaction_date' => $type->isUpcoming() ? null : $data['transaction_date'],
                'status' => $type->isUpcoming() ? 'upcoming' : 'settled',
            ];
            if ($existing) {
                $existing->chooseDateResolutions($data['date_resolutions'] ?? [])->update($attributes);
                $transaction = $existing->refresh();
            } else {
                $transaction = Transaction::recordForCurrency($data['expected_account_currency'] ?? $account->currency,
                    [...$attributes, 'created_by_user_id' => $actor->id], $data['date_resolutions'] ?? []);
            }

            return app(TransactionReceiptService::class)->store($transaction, $data['receipt'] ?? null);
        });
    }
}
