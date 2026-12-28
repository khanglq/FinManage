<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use App\Models\User;
use App\Services\ApplicationSettings;
use App\Services\Finance\CurrencyCatalog;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Reconcile one historical scope under its write fence; never infer unknown monetary data. */
final class ScopeCurrencyBackfill
{
    private const RULE = 'scope-currency-backfill-1';

    public function inspect(FinanceScope $scope, array $goalEvidence = [], bool $current = false): array
    {
        if ($current && DB::transactionLevel() < 1) throw new \LogicException('Current inspection requires a transaction.');
        $scope = FinanceScope::withTrashed()->when($current, fn ($query) => $query->lockForUpdate())->findOrFail($scope->id);
        $sources = [];
        foreach ([
            'accounts' => ['currency', 'opening_balance', 'deleted_at'],
            'transactions' => ['currency_snapshot', 'amount', 'account_id', 'status', 'deleted_at'],
            'budgets' => ['currency_snapshot', 'amount', 'deleted_at'],
            'team_settlement_batches' => ['currency', 'status'],
        ] as $table => $columns) {
            $sources[$table] = DB::table($table)->where('finance_scope_id', $scope->id)
                ->orderBy('id')->when($current, fn ($query) => $query->lockForUpdate())->get(['id', ...$columns])->map(fn ($row) => (array) $row)->all();
        }
        $goals = DB::table('goals')->where('finance_scope_id', $scope->id)->orderBy('id')
            ->when($current, fn ($query) => $query->lockForUpdate())->get(['id', 'name', 'account_id', 'opening_amount', 'target_amount', 'deposit_amount', 'deleted_at'])
            ->map(fn ($row) => (array) $row)->all();
        $goalHistory = DB::table('goal_progress_history')->whereIn('goal_id', array_column($goals, 'id'))
            ->orderBy('id')->when($current, fn ($query) => $query->lockForUpdate())->get(['id', 'goal_id', 'amount'])->map(fn ($row) => (array) $row)->all();
        $teamCounts = [];
        foreach (['team_transaction_splits', 'team_member_settlements', 'team_settlement_payments'] as $table) {
            $query = DB::table($table)->where('finance_scope_id', $scope->id);
            $teamCounts[$table] = $current ? $query->lockForUpdate()->get(['id'])->count() : $query->count();
        }
        $contributions = DB::table('team_contributions')->where('finance_scope_id', $scope->id)->orderBy('id')
            ->when($current, fn ($query) => $query->lockForUpdate())->get(['id', 'finance_operation_id', 'contributor_user_id', 'entry_mode', 'amount'])
            ->map(fn ($row) => (array) $row)->all();
        $contributionLinks = DB::table('finance_operation_transactions as link')
            ->leftJoin('transactions as txn', 'txn.id', '=', 'link.transaction_id')
            ->leftJoin('finance_scopes as linked_scope', 'linked_scope.id', '=', 'txn.finance_scope_id')
            ->whereIn('link.finance_operation_id', array_column($contributions, 'finance_operation_id'))
            ->orderBy('link.id')->when($current, fn ($query) => $query->lockForUpdate())->get(['link.id', 'link.finance_operation_id', 'link.role', 'txn.finance_scope_id',
                'txn.currency_snapshot', 'txn.amount', 'linked_scope.type as scope_type', 'linked_scope.owner_user_id'])
            ->map(fn ($row) => (array) $row)->all();
        $exceptions = [];
        $currencies = [];
        foreach ($sources as $table => $rows) {
            $column = match ($table) {
                'accounts', 'team_settlement_batches' => 'currency',
                default => 'currency_snapshot',
            };
            foreach ($rows as $row) {
                $code = strtoupper(trim((string) $row[$column]));
                if (! isset(CurrencyCatalog::SCALES[$code])) {
                    $exceptions[] = 'unknown_currency';
                } else {
                    $currencies[] = $code;
                }
            }
        }
        $metadata = $scope->metadata ?? [];
        if (array_key_exists('currency', $metadata)) {
            $code = strtoupper(trim((string) $metadata['currency']));
            if (! isset(CurrencyCatalog::SCALES[$code])) $exceptions[] = 'unknown_currency';
            else $currencies[] = $code;
        }
        foreach ($goals as $goal) {
            $account = $goal['account_id'] ? DB::table('accounts')->where('id', $goal['account_id'])
                ->where('finance_scope_id', $scope->id)->when($current, fn ($query) => $query->lockForUpdate())->first(['currency']) : null;
            if ($account && isset(CurrencyCatalog::SCALES[strtoupper((string) $account->currency)])) continue;
            $proofs = collect($goalEvidence)->filter(fn ($proof) => is_array($proof) && (int) ($proof['goal_id'] ?? 0) === (int) $goal['id'])->values();
            $proof = $proofs->count() === 1 ? $proofs[0] : [];
            $code = strtoupper((string) ($proof['currency'] ?? ''));
            $matches = isset(CurrencyCatalog::SCALES[$code])
                && ($proof['name'] ?? null) === $goal['name']
                && is_string($proof['source'] ?? null) && trim($proof['source']) !== ''
                && is_string($proof['source_sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $proof['source_sha256']);
            foreach (['opening_amount', 'target_amount', 'deposit_amount'] as $field) {
                if (! isset($proof[$field]) || ! is_numeric($proof[$field])
                    || ! BigDecimal::of((string) $proof[$field])->isEqualTo((string) $goal[$field])) $matches = false;
            }
            if ($matches) $currencies[] = $code;
            else $exceptions[] = 'unlinked_goal_currency_unknown';
        }
        foreach ($contributions as $contribution) {
            $links = collect($contributionLinks)->where('finance_operation_id', $contribution['finance_operation_id']);
            $teamLinks = $links->where('role', 'team_inflow')->values();
            $personalLinks = $links->where('role', 'personal_outflow')->values();
            $expectedCount = $contribution['entry_mode'] === 'member_personal' ? 2 : 1;
            if (! in_array($contribution['entry_mode'], ['member_personal', 'team_recorded'], true)
                || $links->count() !== $expectedCount || $teamLinks->count() !== 1
                || (int) ($teamLinks[0]['finance_scope_id'] ?? 0) !== (int) $scope->id) {
                $exceptions[] = 'contribution_currency_unverified';
                continue;
            }
            $teamCurrency = strtoupper((string) $teamLinks[0]['currency_snapshot']);
            if (! isset(CurrencyCatalog::SCALES[$teamCurrency])
                || ! BigDecimal::of((string) $teamLinks[0]['amount'])->isEqualTo((string) $contribution['amount'])) {
                $exceptions[] = 'contribution_currency_unverified';
            }
            if ($contribution['entry_mode'] === 'member_personal'
                && ($personalLinks->count() !== 1 || ($personalLinks[0]['scope_type'] ?? null) !== 'personal'
                    || (int) ($personalLinks[0]['owner_user_id'] ?? 0) !== (int) $contribution['contributor_user_id']
                    || strtoupper((string) ($personalLinks[0]['currency_snapshot'] ?? '')) !== $teamCurrency
                    || ! BigDecimal::of((string) ($personalLinks[0]['amount'] ?? '0'))->isEqualTo((string) $contribution['amount']))) {
                $exceptions[] = 'contribution_currency_unverified';
            }
        }
        $currencies = array_values(array_unique($currencies));
        sort($currencies);
        if (count($currencies) > 1) $exceptions[] = 'mixed';
        $currency = count($currencies) === 1 ? $currencies[0] : null;
        $defaultCatalog = null;
        if ($currency === null && $exceptions === []) {
            $defaultCatalog = \App\Models\Setting::whereNull('user_id')->where('key', 'currency_catalog')
                ->when($current, fn ($query) => $query->sharedLock())->first();
            try {
                if (! $defaultCatalog) throw ValidationException::withMessages(['currency' => 'Missing catalog']);
                $settings = \App\Models\Setting::whereNull('user_id')->where('key', 'application')
                    ->when($current, fn ($query) => $query->sharedLock())->first();
                $currency = app(ApplicationSettings::class)->withDefaults($settings?->value ?? [])['currency'];
                app(CurrencyCatalog::class)->assertEnabled(app(CurrencyCatalog::class)->entries($defaultCatalog), $currency);
            } catch (ValidationException) {
                $currency = null;
                $exceptions[] = 'invalid_default_currency';
            }
        }
        $teamObligations = [];
        if ($scope->type === \App\Enums\FinanceScopeType::Team && array_sum($teamCounts) > 0) {
            $teamObligations = app(TeamObligationCurrencyInspector::class)->inspect($scope, $currency, current: $current);
            if (! $teamObligations['valid']) $exceptions[] = 'team_obligations_require_review';
        }
        $openObligations = [];
        if ($scope->type === \App\Enums\FinanceScopeType::Personal) {
            $member = (int) $scope->owner_user_id;
            $splits = DB::table('team_transaction_splits as split')
                ->leftJoin('transactions as txn', 'txn.id', '=', 'split.transaction_id')
                ->where('split.member_user_id', $member)->whereIn('split.status', ['pending', 'included'])
                ->orderBy('split.id')->when($current, fn ($query) => $query->lockForUpdate())->get(['split.id', 'split.amount', 'split.status', 'txn.currency_snapshot']);
            $settlements = DB::table('team_member_settlements as settlement')
                ->leftJoin('team_settlement_batches as batch', 'batch.id', '=', 'settlement.batch_id')
                ->where('settlement.member_user_id', $member)
                ->whereIn('settlement.status', ['open', 'pending_confirmation', 'partial', 'overdue'])
                ->orderBy('settlement.id')->when($current, fn ($query) => $query->lockForUpdate())->get(['settlement.id', 'settlement.amount_due', 'settlement.amount_paid', 'settlement.status', 'batch.currency']);
            $payments = DB::table('team_settlement_payments as payment')
                ->leftJoin('team_member_settlements as settlement', 'settlement.id', '=', 'payment.settlement_id')
                ->leftJoin('team_settlement_batches as batch', 'batch.id', '=', 'settlement.batch_id')
                ->where('payment.member_user_id', $member)->where('payment.status', 'pending_confirmation')
                ->orderBy('payment.id')->when($current, fn ($query) => $query->lockForUpdate())->get(['payment.id', 'payment.amount', 'payment.status', 'batch.currency']);
            $openObligations = ['splits' => $splits->toArray(), 'settlements' => $settlements->toArray(), 'payments' => $payments->toArray()];
            foreach ($splits as $row) {
                if ($currency === null || strtoupper((string) $row->currency_snapshot) !== $currency) $exceptions[] = 'open_obligation_currency_unverified';
            }
            foreach ($settlements->concat($payments) as $row) {
                if ($currency === null || strtoupper((string) $row->currency) !== $currency) $exceptions[] = 'open_obligation_currency_unverified';
            }
        }
        $defaultCatalog = $defaultCatalog?->only(['value', 'version']);
        $exceptions = array_values(array_unique($exceptions));
        sort($exceptions);
        $evidence = compact('sources', 'goals', 'goalHistory', 'teamCounts', 'contributions', 'contributionLinks', 'metadata', 'currencies', 'exceptions', 'currency', 'defaultCatalog', 'openObligations', 'teamObligations', 'goalEvidence');

        return [
            'scope_id' => (int) $scope->id, 'data_revision' => (int) $scope->data_revision,
            'settings_version' => (int) $scope->settings_version, 'currency' => $currency, 'exceptions' => $exceptions,
            'fingerprint' => hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR)), 'goal_evidence' => $goalEvidence,
        ];
    }

    /** @return list<int> */
    private function relatedScopeIds(FinanceScope $scope, bool $current = false): array
    {
        if ($scope->type === \App\Enums\FinanceScopeType::Personal) {
            return app(ScopeCurrencySettings::class)->relatedTeamIds($scope, current: $current);
        }
        if ($scope->type !== \App\Enums\FinanceScopeType::Team) return [];
        $contributionScopes = DB::table('team_contributions as contribution')
            ->join('finance_operation_transactions as link', 'link.finance_operation_id', '=', 'contribution.finance_operation_id')
            ->join('transactions as transaction', 'transaction.id', '=', 'link.transaction_id')
            ->where('contribution.finance_scope_id', $scope->id)->where('link.role', 'personal_outflow')
            ->where('transaction.finance_scope_id', '!=', $scope->id)
            ->when($current, fn ($query) => $query->lockForUpdate())->pluck('transaction.finance_scope_id');
        $paymentScopes = DB::table('team_settlement_payments as payment')
            ->join('transactions as transaction', 'transaction.id', '=', 'payment.personal_transaction_id')
            ->where('payment.finance_scope_id', $scope->id)->where('transaction.finance_scope_id', '!=', $scope->id)
            ->when($current, fn ($query) => $query->lockForUpdate())->pluck('transaction.finance_scope_id');

        return $contributionScopes->concat($paymentScopes)->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
    }

    public function apply(FinanceScope $scope, User $actor, string $runKey, array $preview): array
    {
        $teams = $this->relatedScopeIds($scope);
        $authorize = function () use ($scope, $teams): void {
            if ($scope->type === \App\Enums\FinanceScopeType::Personal) {
                User::whereKey($scope->owner_user_id)->lockForUpdate()->firstOrFail();
                if (array_diff($this->relatedScopeIds($scope, current: true), $teams) !== []) {
                    throw ValidationException::withMessages(['preview' => __('lang.scope_form_stale')]);
                }
            } elseif (array_diff($this->relatedScopeIds($scope, current: true), $teams) !== []) {
                throw ValidationException::withMessages(['preview' => __('lang.scope_form_stale')]);
            }
        };
        return app(ScopeWriteFence::class)->run(array_merge([(int) $scope->id], $teams), function () use ($scope, $actor, $runKey, $preview): array {
            $prior = DB::table('migration_runs')->where('run_key', $runKey)->lockForUpdate()->first();
            if ($prior) {
                if ((int) $prior->scope_id !== (int) $scope->id || (int) $prior->started_by_user_id !== (int) $actor->id
                    || $prior->config_digest !== ($preview['fingerprint'] ?? null)) {
                    throw ValidationException::withMessages(['run_key' => __('lang.scope_form_stale')]);
                }
                return json_decode($prior->result, true, flags: JSON_THROW_ON_ERROR);
            }
            $current = FinanceScope::withTrashed()->lockForUpdate()->findOrFail($scope->id);
            // Preserve catalog/application lock order shared with administrator updates.
            \App\Models\Setting::whereNull('user_id')->where('key', 'currency_catalog')->sharedLock()->first();
            \App\Models\Setting::whereNull('user_id')->where('key', 'application')->sharedLock()->first();
            $fresh = $this->inspect($current, $preview['goal_evidence'] ?? [], current: true);
            if ($current->currency_code !== null || $fresh !== $preview) {
                throw ValidationException::withMessages(['preview' => __('lang.scope_form_stale')]);
            }
            $blocked = $fresh['exceptions'] !== [];
            $result = ['status' => $blocked ? 'blocked' : 'applied', 'currency' => $blocked ? null : $fresh['currency']];
            $now = now();
            $id = DB::table('migration_runs')->insertGetId([
                'run_key' => $runKey, 'run_type' => 'currency_backfill', 'status' => $result['status'],
                'rule_version' => self::RULE, 'scope_id' => $current->id, 'started_by_user_id' => $actor->id,
                'from_settings_version' => $current->settings_version, 'input_revision' => $current->data_revision,
                'config_digest' => $fresh['fingerprint'], 'options' => json_encode(['goal_evidence' => $fresh['goal_evidence']], JSON_THROW_ON_ERROR), 'result' => json_encode($result, JSON_THROW_ON_ERROR),
                'published_at' => $blocked ? null : $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $item = DB::table('migration_items')->insertGetId([
                'migration_run_id' => $id, 'source_table' => 'finance_scopes', 'source_key' => (string) $current->id,
                'target_scope_key' => (string) $current->id, 'rule_version' => self::RULE,
                'source_fingerprint' => $fresh['fingerprint'], 'status' => $result['status'],
                'before_data' => json_encode(['currency_code' => null], JSON_THROW_ON_ERROR),
                'after_data' => json_encode(['currency_code' => $result['currency']], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($fresh['exceptions'] as $code) {
                DB::table('migration_exceptions')->insert(['migration_run_id' => $id, 'migration_item_id' => $item,
                    'code' => $code, 'status' => 'open', 'created_at' => $now, 'updated_at' => $now]);
            }
            if (! $blocked) {
                $current->currency_code = $fresh['currency'];
                $current->settings_version = (int) $current->settings_version + 1;
                $current->data_revision = (int) $current->data_revision + 1;
                $current->save();
                $priorRunIds = DB::table('migration_runs')->where('scope_id', $current->id)
                    ->where('run_type', 'currency_backfill')->where('status', 'blocked')->select('id');
                DB::table('migration_exceptions')->whereIn('migration_run_id', $priorRunIds)->where('status', 'open')
                    ->update(['status' => 'resolved', 'resolved_by_user_id' => $actor->id, 'resolved_at' => $now, 'updated_at' => $now]);

            }

            return $result;
        }, didWrite: static fn (): bool => false, authorizeBeforeConflict: $authorize);
    }
}
