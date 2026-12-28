<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\Setting;
use App\Models\User;
use App\Services\Finance\CurrencyCatalog;
use App\Services\Finance\CurrencyConversionMath;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Fenced currency preflight; unsupported or unreconciled data blocks publication. */
final class CurrencyChangePreview
{
    public function inspect(FinanceScope $scope, User $actor, string $destination, string $rate, array $goalEvidence = []): array
    {
        app(TimezoneChangePreview::class)->assertAuthorized($scope, $actor);
        app(CurrencyConversionMath::class)->convert('0', $rate, $destination);
        $dependencies = app(ScopeChangeDependencies::class);
        $ids = $dependencies->ids($scope);
        $membership = $scope->type === FinanceScopeType::Personal
            ? $dependencies->personalMembershipScopeIds($scope) : null;
        $authorize = function () use ($scope, $actor, $ids, $membership, $dependencies): void {
            if ($scope->type === FinanceScopeType::Personal) {
                app(ScopeCurrentAccess::class)->assertPersonalOwner($scope, $actor);
                if ($membership !== $dependencies->personalMembershipScopeIds($scope, current: true)) {
                    throw new ConflictHttpException(__('lang.scope_preview_changed'));
                }
            } else {
                app(ScopeCurrentAccess::class)->assertScopedPreviewAccess($scope, $actor);
            }
            if ($ids !== $dependencies->ids($scope, current: true)) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        };

        return app(ScopeWriteFence::class)->run($ids, function () use ($scope, $actor, $destination, $rate, $dependencies, $goalEvidence): array {
            $current = FinanceScope::query()->lockForUpdate()->findOrFail($scope->id);
            app(TimezoneChangePreview::class)->assertAuthorized($current, $actor);
            $catalog = Setting::whereNull('user_id')->where('key', 'currency_catalog')->sharedLock()->sole();
            $service = app(CurrencyCatalog::class);
            $service->assertEnabled($service->entries($catalog), $destination);
            if ($current->currency_code === null) {
                throw ValidationException::withMessages(['currency' => __('lang.scope_currency_unreconciled')]);
            }
            if ($current->currency_code === $destination) {
                throw ValidationException::withMessages(['currency' => __('lang.scope_currency_unchanged')]);
            }
            $counts = [];
            foreach (CurrencyChangeRows::TABLES as $table) {
                $counts[$table] = app(CurrencyChangeRows::class)->query($current, $table)->lockForUpdate()->get(['id'])->count();
            }
            $engine = app(CurrencyChangeEngine::class);
            if ($engine instanceof ScopedCurrencyChangeEngine) $engine = $engine->forScope($current);
            $exceptions = $engine->ready() ? [] : ['conversion_not_ready'];
            $linked = DB::table('finance_operation_transactions')->whereIn('transaction_id',
                DB::table('transactions')->where('finance_scope_id', $current->id)->select('id'))->lockForUpdate()->first(['id']) !== null;
            $teamPaymentEngine = $current->type === FinanceScopeType::Team && $engine instanceof TeamSettlementCurrencyChangeEngine;
            $teamPaymentsSupported = $teamPaymentEngine && $engine->hasSupportedPaymentLinks($current);
            $personalPaymentEngine = $current->type === FinanceScopeType::Personal && $engine instanceof PersonalObligationCurrencyChangeEngine;
            $personalPaymentsSupported = $personalPaymentEngine && $engine->hasSupportedPaymentLinks($current);
            if (($linked && ! $teamPaymentsSupported && ! $personalPaymentsSupported)
                || ($teamPaymentEngine && ! $teamPaymentsSupported) || ($personalPaymentEngine && ! $personalPaymentsSupported)) {
                $exceptions[] = 'linked_financial_operations';
            }
            if ($current->type === FinanceScopeType::Personal) {
                $member = (int) $current->owner_user_id;
                $open = DB::table('team_transaction_splits')->where('member_user_id', $member)
                    ->whereIn('status', ['pending', 'included'])->lockForUpdate()->first(['id']) !== null
                    || DB::table('team_member_settlements')->where('member_user_id', $member)
                        ->whereIn('status', ['open', 'pending_confirmation', 'partial', 'overdue'])->lockForUpdate()->first(['id']) !== null
                    || DB::table('team_settlement_payments')->where('member_user_id', $member)
                        ->where('status', 'pending_confirmation')->lockForUpdate()->first(['id']) !== null;
                if ($open && (! $engine instanceof PersonalObligationCurrencyChangeEngine
                    || ! $engine->supportsOpenObligations($current, $destination))) $exceptions[] = 'open_team_obligations';
            }
            $mismatch = DB::table('accounts')->where('finance_scope_id', $current->id)
                ->where(fn ($query) => $query->whereNull('currency')->orWhere('currency', '!=', $current->currency_code))->lockForUpdate()->first(['id']) !== null;
            if ($mismatch) $exceptions[] = 'account_currency_mismatch';
            $mismatch = DB::table('transactions')->where('finance_scope_id', $current->id)
                ->where(fn ($query) => $query->whereNull('currency_snapshot')->orWhere('currency_snapshot', '!=', $current->currency_code))->lockForUpdate()->first(['id']) !== null;
            if ($mismatch) $exceptions[] = 'transaction_currency_mismatch';
            $mismatch = DB::table('budgets')->where('finance_scope_id', $current->id)
                ->where(fn ($query) => $query->whereNull('currency_snapshot')->orWhere('currency_snapshot', '!=', $current->currency_code))->lockForUpdate()->first(['id']) !== null;
            if ($mismatch) $exceptions[] = 'budget_currency_mismatch';
            $obligationIssues = app(CurrencyObligationPreview::class)->inspect($current);
            if ($obligationIssues !== []) $exceptions[] = 'team_obligation_unreconciled';
            $goalLegacy = app(GoalLegacyDepositInspector::class)->inspect($current, $goalEvidence, current: true);
            $exceptions = array_values(array_unique([...$exceptions, ...$goalLegacy['exceptions']]));
            $sampleAccounts = Account::withTrashed()->where('finance_scope_id', $current->id)->orderBy('id')
                ->limit(3)->lockForUpdate()->get()->map(function (Account $account) use ($rate, $destination): array {
                    $before = (string) $account->opening_balance;
                    $after = app(CurrencyConversionMath::class)->convert($before, $rate, $destination);
                    // Keep the exact fractional difference; it is an example, not a scope-wide total.
                    $delta = BigDecimal::of($after)->minus(BigDecimal::of($before)->multipliedBy($rate));
                    return ['id' => (int) $account->id, 'before' => $before, 'after' => $after, 'rounding_delta' => (string) $delta];
                })->all();

            return ['scope_id' => (int) $current->id, 'from' => $current->currency_code, 'to' => $destination,
                'rate' => $rate, 'settings_version' => (int) $current->settings_version,
                'data_revision' => (int) $current->data_revision, 'catalog_version' => (int) $catalog->version,
                'dependency_versions' => $dependencies->snapshot($current, current: true),
                'counts' => $counts, 'sample_accounts' => $sampleAccounts, 'goal_legacy' => $goalLegacy['entries'],
                'goal_evidence' => $goalEvidence, 'obligation_issues' => $obligationIssues, 'exceptions' => $exceptions];
        }, didWrite: static fn (): bool => false, authorizeBeforeConflict: $authorize);
    }
}
