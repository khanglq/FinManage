<?php

namespace App\Services\Reports;

use App\Models\FinanceCategoryMapping;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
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
        return DB::transaction(function () use ($source, $targetScope, $target, $actor, $options): FinanceCategoryMapping {
            $this->scopeLock->acquire($targetScope);
            $dates = $this->validatedEffectiveDates($options);
            $this->validateMapping($source, $targetScope, $target);
            $this->assertNoOverlappingDefault($source, $targetScope, $dates);

            $mapping = FinanceCategoryMapping::query()->create([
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
        return DB::transaction(function () use ($mapping, $target, $actor, $options): FinanceCategoryMapping {
            $scope = FinanceScope::query()->findOrFail($mapping->target_scope_id);
            $this->scopeLock->acquire($scope);
            $mapping = FinanceCategoryMapping::query()->lockForUpdate()->findOrFail($mapping->id);
            $mapping->load('sourceSubCategory', 'targetScope');
            $dates = $this->validatedEffectiveDates($options);
            $this->validateMapping($mapping->sourceSubCategory, $mapping->targetScope, $target);
            $this->assertNoOverlappingDefault($mapping->sourceSubCategory, $mapping->targetScope, $dates, $mapping);

            $before = $mapping->getAttributes();
            $mapping->update([
                'target_sub_category_id' => $target->id,
                'effective_from' => $dates['effective_from'],
                'effective_to' => $dates['effective_to'],
                'created_by_user_id' => $actor->id,
            ]);

            $mapping->refresh();
            $this->revisions->record((int) $scope->id, 'mapping', (int) $mapping->id, 'updated', $actor,
                $before, $mapping->getAttributes(), $options['reason'] ?? null);
            return $mapping;
        });
    }

    public function deleteMapping(FinanceCategoryMapping $mapping, User $actor, ?string $reason = null): void
    {
        $this->revisions->validateReason($reason);
        DB::transaction(function () use ($mapping, $actor, $reason): void {
            $scope = FinanceScope::query()->findOrFail($mapping->target_scope_id);
            $this->scopeLock->acquire($scope);
            $mapping = FinanceCategoryMapping::query()->lockForUpdate()->findOrFail($mapping->id);
            $this->revisions->record((int) $scope->id, 'mapping', (int) $mapping->id, 'deleted', $actor,
                $mapping->getAttributes(), null, $reason);
            $mapping->delete();
        });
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
