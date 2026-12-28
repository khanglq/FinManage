<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Atomic slices; the experimental HTTP entry point remains disabled by default until P02 is verified. */
final class TimezoneChangeApply
{
    public function __construct(
        private readonly TimezoneChangePreviewRegistry $registry,
        private readonly TimezoneChangePreview $previewService,
        private readonly ScopeChangeDependencies $dependencies,
        private readonly ScopeWriteFence $fence,
    ) {}

    /** @return array<string, mixed> */
    public function confirm(string $previewId, User $actor, string $runKey, FinanceScopeType $expectedType): array
    {
        if (! in_array($expectedType, [FinanceScopeType::Personal, FinanceScopeType::Project, FinanceScopeType::Organization, FinanceScopeType::Team], true)) {
            throw new AuthorizationException();
        }
        if (! Str::isUuid($runKey)) {
            throw ValidationException::withMessages(['preview' => __('lang.scope_change_run_invalid')]);
        }
        $existing = DB::table('migration_runs')->where('run_key', $runKey)->first();
        if ($existing) return $this->replay($existing, $previewId, $actor, $expectedType);

        try {
            return DB::transaction(function () use ($previewId, $actor, $runKey, $expectedType): array {
                $existing = DB::table('migration_runs')->where('run_key', $runKey)->first();
                if ($existing) return $this->replay($existing, $previewId, $actor, $expectedType);
                // Registry locks every inventoried scope until this outer transaction ends.
                $preview = $this->registry->readForApply($previewId, $actor);
                $scope = FinanceScope::query()->findOrFail($preview['scope_id']);
                if ($scope->type !== $expectedType) throw new AuthorizationException();
                if ($expectedType === FinanceScopeType::Personal) app(ScopeCurrentAccess::class)->assertPersonalOwner($scope, $actor);
                else app(ScopeCurrentAccess::class)->assertScopedPreviewAccess($scope, $actor);
                if ($preview['exceptions'] !== []) {
                    throw ValidationException::withMessages(['preview' => __('lang.scope_change_preview_blocked')]);
                }
                $groups = $this->groups($preview['changes'], $expectedType);
                $budgetUsesLegacyKey = collect(\Illuminate\Support\Facades\Schema::getIndexes('budgets'))
                    ->contains(fn (array $index): bool => $index['name'] === 'budgets_period_scope_key_unique');
                $batchUsesLegacyKey = collect(\Illuminate\Support\Facades\Schema::getIndexes('team_settlement_batches'))
                    ->contains(fn (array $index): bool => $index['name'] === 'team_settlement_batches_scope_period_unique');
                if ($budgetUsesLegacyKey) $groups = $this->orderBudgetGroups($scope, $groups);
                $runId = DB::table('migration_runs')->insertGetId([
                    'run_key' => $runKey, 'run_type' => 'timezone_change', 'status' => 'applying',
                    'rule_version' => 'timezone-1', 'scope_id' => $scope->id, 'started_by_user_id' => $actor->id,
                    'from_settings_version' => $preview['settings_version'], 'input_revision' => $preview['data_revision'],
                    'options' => json_encode(['preview_id' => $previewId, 'from' => $preview['from'], 'to' => $preview['to']], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                $batchSnapshots = [];
                if ($expectedType === FinanceScopeType::Team) {
                    $closedIds = DB::table('team_settlement_batches')->where('finance_scope_id', $scope->id)
                        ->whereIn('status', ['closed', 'settling', 'settled'])->orderBy('id')->pluck('id');
                    foreach ($closedIds as $id) {
                        $snapshot = $this->closedBatchSnapshot($scope, (int) $id, $preview['from']);
                        if ($snapshot === null) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                        $batchSnapshots[(int) $id] = $snapshot;
                    }
                }
                $applyGroups = function () use ($groups, $scope, $runId, $batchSnapshots): void {
                    $snapshottedBatches = [];
                    foreach ($groups as $group) {
                        $beforeData = $group['before'];
                        if ($group['table'] === 'team_settlement_batches') {
                            $snapshot = $batchSnapshots[$group['id']] ?? null;
                            if ($snapshot !== null) {
                                $beforeData['published_snapshot'] = $snapshot;
                                $snapshottedBatches[] = $group['id'];
                            }
                        }
                        $query = DB::table($group['table'])->where('id', $group['id']);
                        if ($group['table'] === 'goal_progress_history') {
                            $query->whereIn('goal_id', DB::table('goals')->where('finance_scope_id', $scope->id)->select('id'));
                        } elseif ($group['table'] === 'finance_category_mappings') {
                            $query->where('target_scope_id', $scope->id);
                        } else {
                            $query->where('finance_scope_id', $scope->id);
                        }
                        foreach ($group['before'] as $field => $date) {
                            $query->whereDate($field, $date);
                        }
                        try {
                            if ($query->update($group['after']) !== 1) {
                                throw new ConflictHttpException(__('lang.scope_preview_changed'));
                            }
                        } catch (UniqueConstraintViolationException $exception) {
                            if (! in_array($group['table'], ['budgets', 'team_settlement_batches'], true)) throw $exception;
                            throw ValidationException::withMessages(['preview' => __('lang.scope_change_internal_unsupported')]);
                        }
                        DB::table('migration_items')->insert([
                            'migration_run_id' => $runId, 'source_table' => $group['table'], 'source_key' => (string) $group['id'],
                            'target_scope_key' => (string) $scope->id, 'rule_version' => 'timezone-1', 'status' => 'applied',
                            'before_data' => json_encode($beforeData, JSON_THROW_ON_ERROR),
                            'after_data' => json_encode($group['after'], JSON_THROW_ON_ERROR),
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }

                    foreach ($batchSnapshots as $id => $snapshot) {
                        if (in_array($id, $snapshottedBatches, true)) continue;
                        DB::table('migration_items')->insert([
                            'migration_run_id' => $runId, 'source_table' => 'team_settlement_batches', 'source_key' => (string) $id,
                            'target_scope_key' => (string) $scope->id, 'rule_version' => 'timezone-1', 'status' => 'applied',
                            'before_data' => json_encode(['published_snapshot' => $snapshot], JSON_THROW_ON_ERROR),
                            'after_data' => json_encode([], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                };
                foreach ([['team_settlement_batches', $batchUsesLegacyKey], ['budgets', $budgetUsesLegacyKey]] as [$table, $legacy]) {
                    $ids = collect($groups)->where('table', $table)->pluck('id')->map(fn ($id): int => (int) $id)->all();
                    if (! $legacy && $ids !== []) {
                        $previous = $applyGroups;
                        $applyGroups = fn () => app(PeriodSlotMove::class)->run($scope, $table, $ids, $previous, revisionAtPublish: true);
                    }
                }
                $applyGroups();

                $changed = DB::table('finance_scopes')->where('id', $scope->id)->whereNull('active_change_id')
                    ->where('type', $expectedType->value)->where('status', 'active')->whereNull('deleted_at')->where('owner_user_id', $actor->id)
                    ->where('business_timezone', $preview['from'])->where('data_revision', $preview['data_revision'])
                    ->where('settings_version', $preview['settings_version'])->update([
                        'business_timezone' => $preview['to'], 'data_revision' => DB::raw('data_revision + 1'),
                        'settings_version' => DB::raw('settings_version + 1'), 'updated_at' => now(),
                    ]);
                if ($changed !== 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                $result = ['run_id' => (int) $runId, 'status' => 'published', 'scope_id' => (int) $scope->id,
                    'from' => $preview['from'], 'to' => $preview['to'], 'settings_version' => $preview['settings_version'] + 1];
                DB::table('migration_runs')->where('id', $runId)->update(['status' => 'published',
                    'result' => json_encode($result, JSON_THROW_ON_ERROR), 'published_at' => now(), 'updated_at' => now()]);

                return $this->result(DB::table('migration_runs')->where('id', $runId)->first());
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = DB::table('migration_runs')->where('run_key', $runKey)->first();
            if ($existing) return $this->replay($existing, $previewId, $actor, $expectedType);
            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function replay(object $row, string $previewId, User $actor, FinanceScopeType $expectedType): array
    {
        if ($row->run_type !== 'timezone_change' || (int) $row->started_by_user_id !== (int) $actor->id) {
            throw new AuthorizationException();
        }
        $scope = FinanceScope::query()->findOrFail($row->scope_id);
        if ($scope->type !== $expectedType) throw new AuthorizationException();
        $this->previewService->assertAuthorized($scope, $actor);
        $ids = $this->dependencies->ids($scope);

        return $this->fence->run($ids, function () use ($row, $previewId, $actor, $scope, $ids, $expectedType): array {
            $scope = FinanceScope::query()->findOrFail($scope->id);
            $this->previewService->assertAuthorized($scope, $actor);
            if ($expectedType === FinanceScopeType::Personal) app(ScopeCurrentAccess::class)->assertPersonalOwner($scope, $actor);
            else app(ScopeCurrentAccess::class)->assertScopedPreviewAccess($scope, $actor);
            if ($this->dependencies->ids($scope) !== $ids) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $current = DB::table('migration_runs')->where('id', $row->id)->first();
            $options = $current ? json_decode((string) $current->options, true) : null;
            if (! $current || $current->status !== 'published' || ! is_array($options)
                || ($options['preview_id'] ?? null) !== $previewId) {
                throw new ConflictHttpException(__('lang.scope_change_run_invalid'));
            }

            return $this->result($current);
        }, didWrite: static fn (): bool => false);
    }

    /** @param list<array<string, mixed>> $changes @return list<array{table: string, id: int, before: array, after: array}> */
    private function groups(array $changes, FinanceScopeType $scopeType): array
    {
        $allowed = [
            'transaction' => ['transactions', ['transaction_date', 'due_date']],
            'budget' => ['budgets', ['period_start']],
            'goal' => ['goals', ['target_date']],
            'goal_progress_history' => ['goal_progress_history', ['recorded_on']],
        ];
        if ($scopeType === FinanceScopeType::Project) $allowed['project'] = ['projects', ['starts_at', 'ends_at']];
        if ($scopeType === FinanceScopeType::Organization) {
            $allowed['finance_category_mapping'] = ['finance_category_mappings', ['effective_from', 'effective_to']];
        }
        if ($scopeType === FinanceScopeType::Team) {
            $allowed['team_contribution'] = ['team_contributions', ['contributed_at']];
            $allowed['team_settlement_batch'] = ['team_settlement_batches', ['period_start', 'period_end']];
        }
        $groups = [];
        foreach ($changes as $change) {
            $type = $change['entity_type'] ?? null;
            $field = $change['field'] ?? null;
            $id = $change['entity_id'] ?? null;
            if (! is_string($type) || ! isset($allowed[$type]) || ! is_string($field)
                || ! in_array($field, $allowed[$type][1], true) || ! is_int($id) || $id < 1
                || ! is_string($change['before'] ?? null) || ! is_string($change['after'] ?? null)) {
                throw ValidationException::withMessages(['preview' => __('lang.scope_change_internal_unsupported')]);
            }
            $key = $type.':'.$id;
            if (isset($groups[$key]['before'][$field])) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $groups[$key]['table'] = $allowed[$type][0];
            $groups[$key]['id'] = $id;
            $groups[$key]['before'][$field] = $change['before'];
            $groups[$key]['after'][$field] = $change['after'];
        }

        return array_values($groups);
    }

    /** Preserve the closed batch as it existed before changing its projected period. */
    private function closedBatchSnapshot(FinanceScope $scope, int $id, string $timezone): ?array
    {
        $batch = DB::table('team_settlement_batches')->where('finance_scope_id', $scope->id)->where('id', $id)->lockForUpdate()->first();
        if (! $batch) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        if (! in_array($batch->status, ['closed', 'settling', 'settled'], true)) return null;
        $settlements = DB::table('team_member_settlements')->where('finance_scope_id', $scope->id)->where('batch_id', $id)
            ->orderBy('id')->lockForUpdate()->get();
        $ids = $settlements->pluck('id')->all();
        return [
            'timezone' => $timezone,
            'batch' => $batch,
            'settlements' => $settlements->all(),
            'splits' => DB::table('team_transaction_splits')->where('finance_scope_id', $scope->id)
                ->whereIn('team_member_settlement_id', $ids)->orderBy('id')->lockForUpdate()->get()->all(),
            'adjustments' => DB::table('settlement_adjustments')->whereIn('team_member_settlement_id', $ids)
                ->orderBy('id')->lockForUpdate()->get()->all(),
            'payments' => DB::table('team_settlement_payments')->where('finance_scope_id', $scope->id)
                ->whereIn('settlement_id', $ids)->orderBy('id')->lockForUpdate()->get()->all(),
        ];
    }

    /** Order acyclic moves; reject external occupancy and cycles before changing rows. */
    private function orderBudgetGroups(FinanceScope $scope, array $groups): array
    {
        $budgets = [];
        $otherGroups = [];
        foreach ($groups as $group) {
            if ($group['table'] === 'budgets') $budgets[$group['id']] = $group;
            else $otherGroups[] = $group;
        }
        if ($budgets === []) return $groups;
        $schema = \Illuminate\Support\Facades\Schema::class;
        $indexes = collect($schema::getIndexes('budgets'));
        $keyReady = $schema::hasColumns('budgets', ['category_bucket', 'period_month', 'period_slot'])
            && $indexes->contains(fn (array $index): bool => $index['name'] === 'budgets_scope_category_month_slot_unique'
                && $index['unique'] && $index['columns'] === ['finance_scope_id', 'category_bucket', 'period_month', 'period_slot']);
        if (! $keyReady || DB::table('budgets')->where('finance_scope_id', $scope->id)->where('period_slot', '<>', 0)->exists()) {
            throw ValidationException::withMessages(['preview' => __('lang.scope_change_internal_unsupported')]);
        }
        $dependencies = [];
        foreach ($budgets as $id => $group) {
            $row = DB::table('budgets')->where('finance_scope_id', $scope->id)->where('id', $group['id'])->lockForUpdate()->first();
            if (! $row) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $target = $group['after']['period_start'];
            $month = substr($target, 0, 7).'-01';
            $occupants = DB::table('budgets')->where('id', '<>', $row->id)
                ->where('scope_key', $row->scope_key)->whereDate('period_start', $target)->pluck('id')
                ->merge(DB::table('budgets')->where('id', '<>', $row->id)->where('finance_scope_id', $scope->id)
                    ->where('category_bucket', $row->category_bucket)->where('period_month', $month)->where('period_slot', 0)->pluck('id'));
            $dependencies[$id] = [];
            foreach ($occupants->unique() as $occupant) {
                $occupant = (int) $occupant;
                if (! isset($budgets[$occupant])) {
                    throw ValidationException::withMessages(['preview' => __('lang.scope_change_internal_unsupported')]);
                }
                $dependencies[$id][] = $occupant;
            }
        }
        ksort($budgets, SORT_NUMERIC);
        while ($budgets !== []) {
            $progress = false;
            foreach ($budgets as $id => $group) {
                if (array_filter($dependencies[$id], fn (int $dependency): bool => isset($budgets[$dependency]))) continue;
                $otherGroups[] = $group;
                unset($budgets[$id]);
                $progress = true;
            }
            if (! $progress) {
                throw ValidationException::withMessages(['preview' => __('lang.scope_change_internal_unsupported')]);
            }
        }

        return $otherGroups;
    }

    /** @return array<string, mixed> */
    private function result(?object $row): array
    {
        $data = $row ? json_decode((string) $row->result, true) : null;
        if (! is_array($data)) throw new ConflictHttpException(__('lang.scope_change_run_invalid'));

        return ['run_id' => (int) $data['run_id'], 'status' => $data['status'], 'scope_id' => (int) $data['scope_id'],
            'from' => $data['from'], 'to' => $data['to'], 'settings_version' => (int) $data['settings_version']];
    }
}
