<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\TeamSettlementBatch;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Read-only preflight; no change may be applied from this result alone. */
final class TimezoneChangePreview
{
    /** @return array<string, mixed> */
    public function handle(FinanceScope $scope, User $actor, string $destination): array
    {
        return $this->publicPreview($scope, $this->handleForApply($scope, $actor, $destination));
    }

    /** Internal full preflight. Never return this method's result from an endpoint. */
    public function handleForApply(FinanceScope $scope, User $actor, string $destination): array
    {
        return DB::transaction(function () use ($scope, $actor, $destination): array {
            $scope = FinanceScope::query()->findOrFail($scope->id);
            $this->assertAuthorized($scope, $actor);
            if ($scope->getAttribute('active_change_id') !== null) {
                throw new ConflictHttpException(__('lang.scope_change_in_progress'));
            }
            $zones = app(BusinessTimezone::class);
            if (! $zones->valid($destination) || $destination === $scope->business_timezone) {
                throw ValidationException::withMessages(['business_timezone' => __('validation.timezone', ['attribute' => 'business_timezone'])]);
            }
            if (! is_string($scope->business_timezone) || ! $zones->valid($scope->business_timezone)) {
                throw ValidationException::withMessages(['business_timezone' => __('lang.business_timezone_unknown')]);
            }

            $definitions = [
                'transaction' => ['transactions', 'finance_scope_id', ['transaction_date', 'due_date']],
                'budget' => ['budgets', 'finance_scope_id', ['period_start']],
                'goal' => ['goals', 'finance_scope_id', ['target_date']],
                'project' => ['projects', 'finance_scope_id', ['starts_at', 'ends_at']],
                'team_contribution' => ['team_contributions', 'finance_scope_id', ['contributed_at']],
                'team_settlement_batch' => ['team_settlement_batches', 'finance_scope_id', ['period_start', 'period_end']],
                'finance_category_mapping' => ['finance_category_mappings', 'target_scope_id', ['effective_from', 'effective_to']],
            ];
            $anchors = DB::table('scope_time_anchors')->where('scope_id', $scope->id)->get()
                ->keyBy(fn ($anchor): string => $anchor->entity_type.':'.$anchor->entity_id.':'.$anchor->field_key);
            $changes = [];
            $exceptions = [];
            $budgetMonths = [];
            $mappingRanges = [];
            $settlementPeriods = [];
            $closedSettlementRanges = [];
            $counts = ['accounts' => DB::table('accounts')->where('finance_scope_id', $scope->id)->count()];
            foreach ($definitions as $type => [$table, $scopeField, $fields]) {
                $hasPeriodSlot = in_array($type, ['budget', 'team_settlement_batch'], true)
                    && DB::connection()->getSchemaBuilder()->hasColumn($table, 'period_slot');
                $columns = ['id', ...$fields, ...($type === 'budget' ? ['sub_category_id'] : []),
                    ...($type === 'team_settlement_batch' ? ['status'] : []),
                    ...($hasPeriodSlot ? ['period_slot'] : []),
                    ...($type === 'finance_category_mapping' ? ['source_sub_category_id', 'mapping_type'] : [])];
                $rows = DB::table($table)->where($scopeField, $scope->id)->orderBy('id')->get($columns);
                $counts[$table] = $rows->count();
                if (! $hasPeriodSlot && $rows->isNotEmpty() && in_array($type, ['budget', 'team_settlement_batch'], true)) {
                    $exceptions[] = ['code' => 'period_schema_unavailable', 'entity_type' => $type];
                }
                foreach ($rows as $row) {
                    if ($hasPeriodSlot && (int) $row->period_slot !== 0) {
                        $exceptions[] = ['code' => 'period_slot_not_published', 'entity_type' => $type, 'entity_id' => (int) $row->id];
                    }
                    $projectedFields = [];
                    foreach ($fields as $field) {
                        $projected = $this->inspectField($type, (int) $row->id, $field, $row->{$field}, $scope->business_timezone, $destination, $anchors, $changes, $exceptions);
                        $projectedFields[$field] = $projected;
                        if ($type === 'budget' && $projected !== null) {
                            $category = $row->sub_category_id === null ? null : (int) $row->sub_category_id;
                            $month = substr($projected, 0, 7);
                            $key = ($category === null ? 'all' : 'leaf/'.$category).':'.$month;
                            $budgetMonths[$key]['category_id'] = $category;
                            $budgetMonths[$key]['period_month'] = $month;
                            $budgetMonths[$key]['entity_ids'][] = (int) $row->id;
                        }
                    }
                    if ($type === 'finance_category_mapping' && $row->mapping_type === 'default'
                        && ($row->effective_from === null || $projectedFields['effective_from'] !== null)
                        && ($row->effective_to === null || $projectedFields['effective_to'] !== null)) {
                        $mappingRanges[(int) $row->source_sub_category_id][] = ['id' => (int) $row->id,
                            'from' => $projectedFields['effective_from'], 'to' => $projectedFields['effective_to']];
                    }
                    if ($type === 'team_settlement_batch' && $projectedFields['period_start'] !== null
                        && $projectedFields['period_end'] !== null) {
                        $start = $projectedFields['period_start'];
                        $end = $projectedFields['period_end'];
                        if ($start > $end) {
                            $exceptions[] = ['code' => 'settlement_period_inverted', 'entity_type' => $type, 'entity_id' => (int) $row->id];
                        }
                        $key = $start.':'.$end;
                        $settlementPeriods[$key]['period_start'] = $start;
                        $settlementPeriods[$key]['period_end'] = $end;
                        $settlementPeriods[$key]['entity_ids'][] = (int) $row->id;
                        if ($start <= $end && in_array($row->status, [TeamSettlementBatch::STATUS_CLOSED,
                            TeamSettlementBatch::STATUS_SETTLING, TeamSettlementBatch::STATUS_SETTLED], true)) {
                            $closedSettlementRanges[] = ['id' => (int) $row->id, 'from' => $start, 'to' => $end];
                        }
                    }
                    if ($type === 'project' && $projectedFields['starts_at'] !== null && $projectedFields['ends_at'] !== null
                        && $projectedFields['starts_at'] > $projectedFields['ends_at']) {
                        $exceptions[] = ['code' => 'project_period_inverted', 'entity_type' => $type, 'entity_id' => (int) $row->id];
                    }
                }
            }
            foreach ($budgetMonths as $group) {
                if (count($group['entity_ids']) > 1) {
                    $exceptions[] = ['code' => 'budget_month_collision', 'entity_type' => 'budget',
                        'entity_ids' => $group['entity_ids'], 'period_month' => $group['period_month'], 'category_id' => $group['category_id']];
                }
            }
            foreach ($settlementPeriods as $group) {
                if (count($group['entity_ids']) > 1) {
                    $exceptions[] = ['code' => 'settlement_period_collision', 'entity_type' => 'team_settlement_batch',
                        'entity_ids' => $group['entity_ids'], 'period_start' => $group['period_start'], 'period_end' => $group['period_end']];
                }
            }
            usort($closedSettlementRanges, fn (array $a, array $b): int => strcmp($a['from'], $b['from']) ?: $a['id'] <=> $b['id']);
            foreach ($closedSettlementRanges as $i => $left) {
                for ($j = $i + 1; $j < count($closedSettlementRanges); $j++) {
                    $right = $closedSettlementRanges[$j];
                    if ($right['from'] > $left['to']) break;
                    $ids = [$left['id'], $right['id']];
                    sort($ids);
                    $exceptions[] = ['code' => 'settlement_period_overlap', 'entity_type' => 'team_settlement_batch', 'entity_ids' => $ids];
                }
            }
            foreach ($mappingRanges as $sourceId => $ranges) {
                usort($ranges, fn (array $a, array $b): int => strcmp($a['from'] ?? '', $b['from'] ?? '') ?: $a['id'] <=> $b['id']);
                foreach ($ranges as $i => $left) {
                    if ($left['from'] !== null && $left['to'] !== null && $left['from'] > $left['to']) {
                        $exceptions[] = ['code' => 'mapping_inverted', 'entity_type' => 'finance_category_mapping', 'entity_id' => $left['id']];
                    }
                    for ($j = $i + 1; $j < count($ranges); $j++) {
                        $right = $ranges[$j];
                        if ($left['to'] !== null && $right['from'] !== null && $right['from'] > $left['to']) {
                            break;
                        }
                        $ids = [$left['id'], $right['id']];
                        sort($ids);
                        $exceptions[] = ['code' => 'mapping_overlap', 'entity_type' => 'finance_category_mapping',
                            'entity_ids' => $ids, 'source_sub_category_id' => $sourceId];
                    }
                }
            }
            $history = DB::table('goal_progress_history as history')->join('goals as goal', 'goal.id', '=', 'history.goal_id')
                ->where('goal.finance_scope_id', $scope->id)->orderBy('history.id')
                ->get(['history.id', 'history.recorded_on']);
            $counts['goal_progress_history'] = $history->count();
            foreach ($history as $row) {
                $this->inspectField('goal_progress_history', (int) $row->id, 'recorded_on', $row->recorded_on,
                    $scope->business_timezone, $destination, $anchors, $changes, $exceptions);
            }
            foreach ($anchors as $anchor) {
                $exceptions[] = ['code' => 'orphan_anchor', 'entity_type' => $anchor->entity_type,
                    'entity_id' => (int) $anchor->entity_id, 'field' => $anchor->field_key];
            }

            return ['scope_id' => $scope->id, 'from' => $scope->business_timezone, 'to' => $destination,
                'data_revision' => (int) $scope->getAttribute('data_revision'),
                'settings_version' => (int) $scope->getAttribute('settings_version'),
                'counts' => $counts, 'changes' => $changes, 'exceptions' => $exceptions];
        });
    }

    public function publicPreview(FinanceScope $scope, array $preview): array
    {
        $restricted = match ($scope->type) {
            FinanceScopeType::Organization => ['finance_category_mapping'],
            FinanceScopeType::Team => ['team_settlement_batch', 'team_contribution'],
            default => [],
        };
        if ($restricted === []) return $preview;
        if ($scope->type === FinanceScopeType::Organization) unset($preview['counts']['finance_category_mappings']);
        if ($scope->type === FinanceScopeType::Team) unset($preview['counts']['team_settlement_batches'], $preview['counts']['team_contributions']);
        $preview['changes'] = array_values(array_filter($preview['changes'],
            fn (array $item): bool => ! in_array($item['entity_type'] ?? null, $restricted, true)));
        $hiddenExceptions = false;
        $preview['exceptions'] = array_values(array_filter($preview['exceptions'], function (array $item) use (&$hiddenExceptions, $restricted): bool {
            if (! in_array($item['entity_type'] ?? null, $restricted, true)) return true;
            $hiddenExceptions = true;
            return false;
        }));
        if ($hiddenExceptions) $preview['exceptions'][] = ['code' => 'restricted_dependency_exception'];

        return $preview;
    }

    public function assertAuthorized(FinanceScope $scope, User $actor): void
    {
        $active = User::query()->whereKey($actor->id)->where('status', 'active')->exists();
        $isOwner = (int) $scope->owner_user_id === (int) $actor->id;
        $member = $scope->type === FinanceScopeType::Personal || FinanceScopeMember::query()
            ->where('finance_scope_id', $scope->id)->where('user_id', $actor->id)->where('status', 'active')->exists();
        if (! $active || ! $isOwner || ! $member || $scope->status !== 'active') {
            throw new AuthorizationException();
        }
        $this->authorizeFinancialPreview($scope, $actor);
    }

    private function authorizeFinancialPreview(FinanceScope $scope, User $actor): void
    {
        if ($scope->type === FinanceScopeType::Personal) {
            return;
        }
        $permissions = app(PermissionProvider::class);
        $context = match ($scope->type) {
            FinanceScopeType::Project => FinanceContext::project($scope),
            FinanceScopeType::Organization => FinanceContext::organization($scope),
            FinanceScopeType::Team => FinanceContext::team($scope),
            default => throw new AuthorizationException(),
        };
        $management = match ($scope->type) {
            FinanceScopeType::Project => 'projects.update',
            FinanceScopeType::Team => 'teams.update',
            default => null,
        };
        if ($management !== null && ! $permissions->canInScope($actor, $scope, $management)) {
            throw new AuthorizationException();
        }
        foreach (['transactions' => 'transactions.view', 'accounts' => 'accounts.view',
            'budgets' => 'budgets.view', 'goals' => 'goals.view'] as $table => $permission) {
            if (DB::table($table)->where('finance_scope_id', $scope->id)->exists()
                && ! $permissions->canInScope($actor, $scope, $permission)) {
                throw new AuthorizationException();
            }
        }
        $categoryIds = collect();
        foreach (['transactions', 'budgets'] as $table) {
            $categoryIds = $categoryIds->merge(DB::table($table)->where('finance_scope_id', $scope->id)
                ->whereNotNull('sub_category_id')->pluck('sub_category_id'));
        }
        if ($categoryIds->isNotEmpty()) {
            $allowed = app(CategoryScopeService::class)->includingArchived()->forUser($actor, $context)->allowedSubCategoryIds();
            if ($categoryIds->map(fn ($id): int => (int) $id)->diff($allowed)->isNotEmpty()) {
                throw new AuthorizationException();
            }
        }
        if ($scope->type === FinanceScopeType::Organization) {
            $sources = DB::table('finance_category_mappings as mapping')
                ->leftJoin('sub_categories as source', 'source.id', '=', 'mapping.source_sub_category_id')
                ->where('mapping.target_scope_id', $scope->id)
                ->get(['mapping.source_sub_category_id', 'source.finance_scope_id']);
            foreach ($sources->groupBy('finance_scope_id') as $sourceScopeId => $rows) {
                $sourceScope = FinanceScope::query()->find($sourceScopeId);
                if (! $sourceScope || $sourceScope->type !== FinanceScopeType::Project
                    || (int) $sourceScope->parent_scope_id !== (int) $scope->id) {
                    throw new AuthorizationException();
                }
            }
        }
    }

    private function inspectField(string $type, int $id, string $field, mixed $value, string $source, string $destination,
        \Illuminate\Support\Collection $anchors, array &$changes, array &$exceptions): ?string
    {
        if ($value === null) {
            return null;
        }
        $key = $type.':'.$id.':'.$field;
        $anchor = $anchors->get($key);
        if (! $anchor) {
            $exceptions[] = ['code' => 'missing_anchor', 'entity_type' => $type, 'entity_id' => $id, 'field' => $field];
            return null;
        }
        $anchors->forget($key);
        $rawInstant = $anchor->instant_utc;
        $validFormat = is_string($rawInstant)
            && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $rawInstant);
        $normal = $validFormat ? explode('.', $rawInstant, 2) : [];
        $normalized = $validFormat ? $normal[0].'.'.str_pad($normal[1] ?? '', 6, '0') : '';
        $parsed = $validFormat ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $normalized, new \DateTimeZone('UTC')) : false;
        $errors = \DateTimeImmutable::getLastErrors();
        if (! $parsed || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
            || $parsed->format('Y-m-d H:i:s.u') !== $normalized) {
            $exceptions[] = ['code' => 'invalid_anchor', 'entity_type' => $type, 'entity_id' => $id, 'field' => $field];
            return null;
        }
        $instant = CarbonImmutable::instance($parsed);
        $before = substr((string) $value, 0, 10);
        if ($instant->setTimezone($source)->toDateString() !== $before) {
            $exceptions[] = ['code' => 'projection_mismatch', 'entity_type' => $type, 'entity_id' => $id, 'field' => $field];
            return null;
        }
        if (! $this->validAnchorProvenance($anchor, $parsed)) {
            $exceptions[] = ['code' => 'invalid_anchor_provenance', 'entity_type' => $type, 'entity_id' => $id, 'field' => $field];
            return null;
        }
        $after = $instant->setTimezone($destination)->toDateString();
        if ($before !== $after) {
            $changes[] = ['entity_type' => $type, 'entity_id' => $id, 'field' => $field,
                'before' => $before, 'after' => $after, 'instant_utc' => $instant->toISOString()];
        }

        return $after;
    }

    /** Check recorded provenance without reinterpreting it with a potentially newer tzdata version. */
    private function validAnchorProvenance(object $anchor, \DateTimeImmutable $instant): bool
    {
        if (! is_string($anchor->origin_zone) || ! app(BusinessTimezone::class)->valid($anchor->origin_zone)
            || ! is_string($anchor->original_local_date) || ! is_string($anchor->zone_rules_version)
            || trim($anchor->zone_rules_version) === ''
            || ! in_array($anchor->source_kind, ['exact', 'local_midnight', 'explicit_local', 'auto_local'], true)
            || filter_var($anchor->origin_offset_seconds, FILTER_VALIDATE_INT) === false
            || abs((int) $anchor->origin_offset_seconds) >= 86400
            || filter_var($anchor->source_revision, FILTER_VALIDATE_INT) === false || (int) $anchor->source_revision < 1) {
            return false;
        }
        $local = $instant->modify(sprintf('%+d seconds', (int) $anchor->origin_offset_seconds));

        return $local->format('Y-m-d') === $anchor->original_local_date
            && ($anchor->source_kind !== 'local_midnight' || $local->format('H:i:s.u') === '00:00:00.000000');
    }
}
