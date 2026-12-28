<?php

namespace App\Services\Reports;

use App\Finance\FinanceContext;
use App\Infrastructure\Auth\CategoryScopeSnapshotLock;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Caller holds the Organization and Project scope locks until the response is built. */
final class ProjectPortfolioFinance
{
    public function forProject(Project $project, FinanceScope $scope, FinanceScope $organization, User $actor): ?array
    {
        if (DB::transactionLevel() < 1) throw new \LogicException('Portfolio finance requires a locked snapshot.');
        if ((int) $scope->parent_scope_id !== (int) $organization->id) return null;
        $member = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
            ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
        if (! $member || ! app(ScopedPermissionReadLock::class)->allows($actor, $scope, 'reports.categories.view')) return null;
        $snapshot = $project->financeScope;
        abort_unless($snapshot && (int) $snapshot->data_revision === (int) $scope->data_revision
            && (int) $snapshot->settings_version === (int) $scope->settings_version
            && (int) $snapshot->parent_scope_id === (int) $scope->parent_scope_id
            && $snapshot->currency_code === $scope->currency_code, 409);
        abort_if($scope->active_change_id !== null, 409, __('lang.scope_change_in_progress'));
        app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $scope->id);
        abort_unless(app(CategoryScopeSnapshotLock::class)->matches((int) $scope->id), 409);
        $currency = $scope->currency_code;
        if (! $currency) return null;
        $query = Transaction::query()->forProject($project)->where('status', 'settled')->whereIn('type', ['income', 'expense']);
        app(CategoryScopeService::class)->includingArchived()->applyToTransactions($query, $actor, FinanceContext::project($project));
        $income = BigDecimal::zero();
        $expense = BigDecimal::zero();
        foreach ($query->with('account')->get() as $transaction) {
            if (app(TransactionCurrencyReader::class)->historical($transaction) !== $currency) return null;
            if ($transaction->type === 'income') $income = $income->plus($transaction->amount);
            else $expense = $expense->plus($transaction->amount);
        }
        $coverage = app(ProjectMappingCoverage::class)->forProject($project, $organization, $actor);
        return ['currency' => $currency, 'income' => (string) $income->toScale(3),
            'expense' => (string) $expense->toScale(3), 'net' => (string) $income->minus($expense)->toScale(3),
            'coverage' => ['mapped' => $coverage['mapped'], 'total' => $coverage['total'], 'as_of' => $coverage['as_of']]];
    }
}
