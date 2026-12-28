<?php

namespace App\Services\Reports;

use App\Models\FinanceCategoryMapping;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Scopes\ScopeWriteFence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class CategoryMappingService
{
    public function __construct(
        private readonly ReportingScopeValidator $scopeValidator,
        private readonly ReportingScopeLock $scopeLock,
        private readonly ReportingRevisionLogger $revisions,
    ) {}

    /**
     * @param  array{effective_from?: string|null, effective_to?: string|null, reason?: string|null}  $options
     */
    public function createMapping(
        SubCategory $source,
        FinanceScope $targetScope,
        SubCategory $target,
        User $actor,
        array $options = [],
    ): FinanceCategoryMapping {
        $this->revisions->validateReason($options['reason'] ?? null);
        $sourceScopeId = (int) $source->finance_scope_id;
        return app(ScopeWriteFence::class)->run([(int) $targetScope->id, $sourceScopeId], function () use ($source, $targetScope, $target, $actor, $options, $sourceScopeId): FinanceCategoryMapping {
            $this->scopeLock->acquire($targetScope);
            if (array_key_exists('scope_settings_version', $options)) {
                app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $targetScope->id, $options['scope_settings_version']);
            }
            $source = SubCategory::withTrashed()->lockForUpdate()->findOrFail($source->id);
            $this->assertSourceScopeUnchanged($source, $sourceScopeId);
            $dates = $this->validatedEffectiveDates($options);
            $this->validateMapping($source, $targetScope, $target);
            $this->assertNoOverlappingDefault($source, $targetScope, $dates);

            $mapping = new FinanceCategoryMapping([
                'source_sub_category_id' => $source->id,
                'target_scope_id' => $targetScope->id,
                'target_sub_category_id' => $target->id,
                'mapping_type' => 'default',
                'allocation_percent' => 100,
                'priority' => 0,
                'effective_from' => $dates['effective_from'],
                'effective_to' => $dates['effective_to'],
                'created_by_user_id' => $actor->id,
            ]);
            $mapping->chooseDateResolutions($options['date_resolutions'] ?? [])->save();
            $this->revisions->record((int) $targetScope->id, 'mapping', (int) $mapping->id, 'created', $actor,
                null, $mapping->getAttributes(), $options['reason'] ?? null);
            return $mapping;
        });
    }

    /**
     * @param  array{effective_from?: string|null, effective_to?: string|null, reason?: string|null}  $options
     */
    public function updateMapping(
        FinanceCategoryMapping $mapping,
        SubCategory $target,
        User $actor,
        array $options = [],
    ): FinanceCategoryMapping {
        $this->revisions->validateReason($options['reason'] ?? null);
        $sourceScopeId = $this->sourceScopeId($mapping);
        $targetScopeId = (int) $mapping->target_scope_id;
        return app(ScopeWriteFence::class)->run([$targetScopeId, $sourceScopeId], function () use ($mapping, $target, $actor, $options, $sourceScopeId, $targetScopeId): FinanceCategoryMapping {
            $scope = FinanceScope::query()->findOrFail($mapping->target_scope_id);
            $this->scopeLock->acquire($scope);
            if (array_key_exists('scope_settings_version', $options)) {
                app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $scope->id, $options['scope_settings_version']);
            }
            $mapping = FinanceCategoryMapping::query()->lockForUpdate()->findOrFail($mapping->id);
            if ((int) $mapping->target_scope_id !== $targetScopeId) {
                throw ValidationException::withMessages(['mapping' => __('lang.transaction_scope_transfer_unavailable')]);
            }
            $mapping->load('sourceSubCategory', 'targetScope');
            $this->assertSourceScopeUnchanged($mapping->sourceSubCategory, $sourceScopeId);
            $dates = $this->validatedEffectiveDates($options);
            $this->validateMapping($mapping->sourceSubCategory, $mapping->targetScope, $target);
            $this->assertNoOverlappingDefault($mapping->sourceSubCategory, $mapping->targetScope, $dates, $mapping);

            $before = $mapping->getAttributes();
            $mapping->fill([
                'target_sub_category_id' => $target->id,
                'effective_from' => $dates['effective_from'],
                'effective_to' => $dates['effective_to'],
                'created_by_user_id' => $actor->id,
            ])->chooseDateResolutions($options['date_resolutions'] ?? [])->save();

            $mapping->refresh();
            $this->revisions->record((int) $scope->id, 'mapping', (int) $mapping->id, 'updated', $actor,
                $before, $mapping->getAttributes(), $options['reason'] ?? null);
            return $mapping;
        });
    }

    public function deleteMapping(FinanceCategoryMapping $mapping, User $actor, ?string $reason = null): void
    {
        $this->revisions->validateReason($reason);
        $sourceScopeId = $this->sourceScopeId($mapping);
        $targetScopeId = (int) $mapping->target_scope_id;
        app(ScopeWriteFence::class)->run([$targetScopeId, $sourceScopeId], function () use ($mapping, $actor, $reason, $sourceScopeId, $targetScopeId): void {
            $scope = FinanceScope::query()->findOrFail($mapping->target_scope_id);
            $this->scopeLock->acquire($scope);
            $mapping = FinanceCategoryMapping::query()->lockForUpdate()->findOrFail($mapping->id);
            if ((int) $mapping->target_scope_id !== $targetScopeId) {
                throw ValidationException::withMessages(['mapping' => __('lang.transaction_scope_transfer_unavailable')]);
            }
            $this->assertSourceScopeUnchanged($mapping->sourceSubCategory()->firstOrFail(), $sourceScopeId);
            $this->revisions->record((int) $scope->id, 'mapping', (int) $mapping->id, 'deleted', $actor,
                $mapping->getAttributes(), null, $reason);
            $mapping->delete();
        });
    }

    private function sourceScopeId(FinanceCategoryMapping $mapping): int
    {
        return (int) $mapping->sourceSubCategory()->firstOrFail()->finance_scope_id;
    }

    private function assertSourceScopeUnchanged(SubCategory $source, int $expectedScopeId): void
    {
        if ((int) $source->finance_scope_id !== $expectedScopeId) {
            throw ValidationException::withMessages(['mapping' => __('lang.transaction_scope_transfer_unavailable')]);
        }
    }

    private function validateMapping(
        SubCategory $source,
        FinanceScope $targetScope,
        SubCategory $target,
    ): void {
        $this->scopeValidator->assertSourceSubCategoryCanRollUp($source, $targetScope);
        $this->scopeValidator->assertTargetSubCategoryBelongsToScope($target, $targetScope);
        $this->scopeValidator->assertSameCategoryDirection($source, $target);

        if ((int) $source->id === (int) $target->id) {
            throw ValidationException::withMessages([
                'target_sub_category_id' => __('lang.category_mapping_same_category_invalid'),
            ]);
        }
    }

    /**
     * @param  array{effective_from: string|null, effective_to: string|null}  $dates
     */
    private function assertNoOverlappingDefault(
        SubCategory $source,
        FinanceScope $targetScope,
        array $dates,
        ?FinanceCategoryMapping $except = null,
    ): void {
        $query = FinanceCategoryMapping::query()
            ->where('source_sub_category_id', $source->id)
            ->where('target_scope_id', $targetScope->id)
            ->where('mapping_type', 'default');

        if ($except) {
            $query->whereKeyNot($except->id);
        }

        $this->applyOverlapFilter($query, $dates['effective_from'], $dates['effective_to']);

        // A locking read sees the latest committed mappings under MySQL REPEATABLE READ.
        if ($query->lockForUpdate()->first(['id'])) {
            throw ValidationException::withMessages([
                'mapping' => __('lang.category_mapping_overlap_invalid'),
            ]);
        }
    }

    private function applyOverlapFilter(
        Builder $query,
        ?string $effectiveFrom,
        ?string $effectiveTo,
    ): void {
        if ($effectiveTo !== null) {
            $query->where(function (Builder $dateQuery) use ($effectiveTo): void {
                $dateQuery
                    ->whereNull('effective_from')
                    ->orWhereDate('effective_from', '<=', $effectiveTo);
            });
        }

        if ($effectiveFrom !== null) {
            $query->where(function (Builder $dateQuery) use ($effectiveFrom): void {
                $dateQuery
                    ->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $effectiveFrom);
            });
        }
    }

    /**
     * @param  array{effective_from?: string|null, effective_to?: string|null}  $options
     * @return array{effective_from: string|null, effective_to: string|null}
     */
    private function validatedEffectiveDates(array $options): array
    {
        $effectiveFrom = $this->normalizeDate($options['effective_from'] ?? null);
        $effectiveTo = $this->normalizeDate($options['effective_to'] ?? null);

        if ($effectiveFrom && $effectiveTo && $effectiveFrom > $effectiveTo) {
            throw ValidationException::withMessages([
                'effective_to' => __('lang.category_mapping_effective_dates_invalid'),
            ]);
        }

        return [
            'effective_from' => $effectiveFrom,
            'effective_to' => $effectiveTo,
        ];
    }

    private function normalizeDate(?string $date): ?string
    {
        return $date ? CarbonImmutable::parse($date)->toDateString() : null;
    }
}
