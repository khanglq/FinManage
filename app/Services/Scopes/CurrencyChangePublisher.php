<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Internal publication coordinator. The production engine remains disabled. */
final class CurrencyChangePublisher
{
    public function confirm(string $previewId, User $actor, string $runKey): array
    {
        if ($runKey === '' || strlen($runKey) > 100 || ! preg_match('/^[A-Za-z0-9:_-]+$/D', $runKey)) {
            throw ValidationException::withMessages(['run_key' => __('lang.scope_change_run_invalid')]);
        }
        $previewRow = DB::table('migration_runs')->where('run_key', $previewId)->where('run_type', 'currency_preview')->first();
        if (! $previewRow || (int) $previewRow->started_by_user_id !== (int) $actor->id) throw new AuthorizationException();
        $scope = FinanceScope::query()->findOrFail($previewRow->scope_id);
        $dependencies = app(ScopeChangeDependencies::class);
        $ids = $dependencies->ids($scope);
        $memberships = $scope->type === FinanceScopeType::Personal ? $dependencies->personalMembershipScopeIds($scope) : null;
        $authorize = function () use ($scope, $actor, $ids, $memberships, $dependencies): void {
            if ($scope->type === FinanceScopeType::Personal) {
                app(ScopeCurrentAccess::class)->assertPersonalOwner($scope, $actor);
                if ($memberships !== $dependencies->personalMembershipScopeIds($scope, current: true)) {
                    throw new ConflictHttpException(__('lang.scope_preview_changed'));
                }
            } else {
                app(ScopeCurrentAccess::class)->assertScopedPreviewAccess($scope, $actor);
            }
            app(TimezoneChangePreview::class)->assertAuthorized($scope, $actor);
            if ($ids !== $dependencies->ids($scope, current: true)) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        };

        return app(ScopeWriteFence::class)->run($ids, function () use ($scope, $actor, $previewId, $runKey): array {
            $prior = DB::table('migration_runs')->where('run_key', $runKey)->lockForUpdate()->first();
            if ($prior) {
                $options = json_decode((string) $prior->options, true, flags: JSON_THROW_ON_ERROR);
                if ($prior->run_type !== 'currency_change' || $prior->status !== 'published'
                    || (int) $prior->scope_id !== (int) $scope->id || (int) $prior->started_by_user_id !== (int) $actor->id
                    || ($options['preview_id'] ?? null) !== $previewId) {
                    throw ValidationException::withMessages(['run_key' => __('lang.scope_change_run_invalid')]);
                }

                $result = json_decode((string) $prior->result, true, flags: JSON_THROW_ON_ERROR);

                return ['scope_id' => (int) $result['scope_id'], 'currency' => $result['currency'],
                    'settings_version' => (int) $result['settings_version'], 'run_id' => (int) $result['run_id']];
            }

            $preview = app(CurrencyChangePreviewRegistry::class)->readForApply($previewId, $actor);
            $current = FinanceScope::query()->lockForUpdate()->findOrFail($scope->id);
            $now = now();
            try {
                $id = DB::table('migration_runs')->insertGetId([
                    'run_key' => $runKey, 'run_type' => 'currency_change', 'status' => 'applying', 'rule_version' => 'currency-1',
                    'scope_id' => $current->id, 'started_by_user_id' => $actor->id,
                    'from_settings_version' => $preview['settings_version'], 'input_revision' => $preview['data_revision'],
                    'options' => json_encode(['preview_id' => $previewId, 'from' => $preview['from'],
                        'to' => $preview['to'], 'rate' => $preview['rate']], JSON_THROW_ON_ERROR),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $expectedIds = [];
            foreach ($preview['counts'] as $table => $count) {
                $expectedIds[$table] = app(CurrencyChangeRows::class)->query($current, $table)
                    ->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($value): string => (string) $value)->all();
                if (count($expectedIds[$table]) !== $count) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            app(CurrencyChangeEngine::class)->apply($current, $preview, (int) $id);
            $this->assertAuditComplete((int) $id, $current, $expectedIds);
            $metadata = $current->metadata ?? [];
            if ($current->type === FinanceScopeType::Team && array_key_exists('currency', $metadata)) {
                $metadata['currency'] = $preview['to'];
                $current->metadata = $metadata;
            }
            $current->currency_code = $preview['to'];
            $current->settings_version = $preview['settings_version'] + 1;
            $current->data_revision = $preview['data_revision'] + 1;
            $current->save();
            $result = ['scope_id' => (int) $current->id, 'currency' => $current->currency_code,
                'settings_version' => (int) $current->settings_version, 'run_id' => (int) $id];
            DB::table('migration_runs')->where('id', $id)->update(['status' => 'published',
                'result' => json_encode($result, JSON_THROW_ON_ERROR), 'published_at' => $now, 'updated_at' => $now]);

            return $result;
        }, didWrite: static fn (): bool => false, authorizeBeforeConflict: $authorize);
    }
    private function assertAuditComplete(int $runId, FinanceScope $scope, array $expectedIds): void
    {
        foreach ($expectedIds as $table => $ids) {
            $afterIds = app(CurrencyChangeRows::class)->query($scope, $table)->orderBy('id')->lockForUpdate()->pluck('id')
                ->map(fn ($value): string => (string) $value)->all();
            $items = DB::table('migration_items')->where('migration_run_id', $runId)
                ->where('source_table', $table)->where('target_scope_key', (string) $scope->id)
                ->orderBy('source_key')->lockForUpdate()->get(['source_key', 'before_data', 'after_data', 'status']);
            $itemIds = $items->pluck('source_key')->map(fn ($value): string => (string) $value)->all();
            sort($ids, SORT_STRING);
            sort($afterIds, SORT_STRING);
            sort($itemIds, SORT_STRING);
            if ($ids !== $afterIds || $ids !== $itemIds) {
                throw new \LogicException('Currency change audit does not cover the source rows.');
            }
            foreach ($items as $item) {
                $after = json_decode((string) $item->after_data, true);
                if ($item->status !== 'applied' || ! is_array(json_decode((string) $item->before_data, true))
                    || ! is_array($after)) {
                    throw new \LogicException('Currency change audit has an invalid before or after image.');
                }
                $this->assertStoredValues($scope, $table, $item->source_key, $after);
            }
        }
    }

    private function assertStoredValues(FinanceScope $scope, string $table, string $id, array $after): void
    {
        [$amounts, $currencies] = match ($table) {
            'accounts' => [['opening_balance'], ['currency']],
            'transactions', 'budgets' => [['amount'], ['currency_snapshot']],
            'goals' => [['opening_amount', 'target_amount', 'deposit_amount'], []],
            'goal_progress_history', 'team_contributions', 'team_transaction_splits',
            'team_settlement_payments', 'settlement_adjustments' => [['amount'], []],
            'team_settlement_batches' => [[], ['currency']],
            'team_member_settlements' => [['amount_due', 'amount_paid'], []],
            default => throw new \LogicException('Unknown currency audit table.'),
        };
        $stored = app(CurrencyChangeRows::class)->query($scope, $table)->where('id', $id)
            ->lockForUpdate()->first([...$amounts, ...$currencies]);
        if (! $stored) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        foreach ($amounts as $field) {
            if (! array_key_exists($field, $after) || $stored->$field === null
                || ! BigDecimal::of((string) $stored->$field)->isEqualTo((string) $after[$field])) {
                throw ValidationException::withMessages(['amount' => __('lang.scope_currency_storage_precision')]);
            }
        }
        foreach ($currencies as $field) {
            if (! array_key_exists($field, $after) || $stored->$field !== $after[$field]) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
        }
    }
}
