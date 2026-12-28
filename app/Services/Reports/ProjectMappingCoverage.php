<?php

namespace App\Services\Reports;

use App\Finance\FinanceContext;
use App\Models\FinanceCategoryMapping;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;

final class ProjectMappingCoverage
{
    public function forProject(Project $project, FinanceScope $organization, User $actor): array
    {
        try { $date = app(\App\Services\Scopes\BusinessClock::class)->today($organization->business_timezone); }
        catch (\InvalidArgumentException) { abort(409, __('lang.business_timezone_unknown')); }
        $allowed = app(CategoryScopeService::class)->forUser($actor, FinanceContext::project($project))->allowedSubCategoryIds();
        $leaves = SubCategory::query()->where('finance_scope_id', $project->finance_scope_id)->whereIn('id', $allowed)
            ->where('is_active', true)->whereDoesntHave('children')
            ->whereHas('category', fn ($query) => $query->where('is_active', true)->whereNull('deleted_at'))
            ->with('category:id,name')->orderBy('name')->get(['id', 'name', 'category_id', 'path']);
        $ancestors = $leaves->flatMap(fn ($leaf) => array_filter(explode('/', trim((string) $leaf->path, '/')), 'ctype_digit'))
            ->map(fn ($id) => (int) $id)->unique()->values();
        $inactive = SubCategory::withTrashed()->whereIn('id', $ancestors)
            ->where(fn ($query) => $query->where('is_active', false)->orWhereNotNull('deleted_at'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $leaves = $leaves->reject(fn ($leaf) => collect(explode('/', trim((string) $leaf->path, '/')))
            ->contains(fn ($id) => (int) $id !== (int) $leaf->id && in_array((int) $id, $inactive, true)))->values();
        $mapped = FinanceCategoryMapping::query()->where('target_scope_id', $organization->id)
            ->where('mapping_type', 'default')->whereIn('source_sub_category_id', $leaves->pluck('id'))
            ->where(fn ($query) => $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', $date))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->pluck('source_sub_category_id')->map(fn ($id) => (int) $id)->all();
        $rows = $leaves->map(fn ($leaf) => ['id' => $leaf->id, 'name' => $leaf->name,
            'category' => $leaf->category?->name, 'mapped' => in_array((int) $leaf->id, $mapped, true)])->values();
        return ['as_of' => $date, 'rows' => $rows, 'mapped' => $rows->where('mapped', true)->count(), 'total' => $rows->count()];
    }
}
