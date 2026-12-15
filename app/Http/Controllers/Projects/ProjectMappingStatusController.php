<?php

namespace App\Http\Controllers\Projects;

use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Models\FinanceCategoryMapping;
use App\Models\Project;
use App\Models\SubCategory;
use App\Services\Auth\CategoryScopeService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ProjectMappingStatusController extends Controller
{
    public function __invoke(Request $request, Project $project): Response
    {
        $project->loadMissing('financeScope.parent');
        $scope = $project->financeScope;
        $organization = $scope?->parent;
        abort_unless($organization && $organization->type === \App\Enums\FinanceScopeType::Organization, 404);
        $date = now($organization->business_timezone ?: config('app.timezone'))->toDateString();
        $allowed = app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::project($project))->allowedSubCategoryIds();
        $leaves = SubCategory::query()->where('finance_scope_id', $scope->id)->whereIn('id', $allowed)
            ->where('is_active', true)->whereDoesntHave('children')
            ->whereHas('category', fn ($query) => $query->where('is_active', true)->whereNull('deleted_at'))
            ->with('category:id,name')->orderBy('name')->get(['id', 'name', 'category_id', 'path']);
        $ancestorIds = $leaves->flatMap(fn ($leaf) => array_filter(explode('/', trim((string) $leaf->path, '/')), 'ctype_digit'))
            ->map(fn ($id) => (int) $id)->unique()->values();
        $inactiveAncestors = SubCategory::withTrashed()->whereIn('id', $ancestorIds)
            ->where(fn ($query) => $query->where('is_active', false)->orWhereNotNull('deleted_at'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $leaves = $leaves->reject(fn ($leaf) => collect(explode('/', trim((string) $leaf->path, '/')))
            ->contains(fn ($id) => (int) $id !== (int) $leaf->id && in_array((int) $id, $inactiveAncestors, true)))->values();
        $mapped = FinanceCategoryMapping::query()->where('target_scope_id', $organization->id)
            ->where('mapping_type', 'default')->whereIn('source_sub_category_id', $leaves->pluck('id'))
            ->where(fn ($query) => $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', $date))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->pluck('source_sub_category_id')->map(fn ($id) => (int) $id)->all();
        $rows = $leaves->map(fn ($leaf) => [
            'id' => $leaf->id, 'name' => $leaf->name, 'category' => $leaf->category?->name,
            'mapped' => in_array((int) $leaf->id, $mapped, true),
        ])->values();

        return Inertia::render('Projects/MappingStatus', [
            'project' => ['name' => $project->name, 'code' => $project->code],
            'as_of' => $date, 'rows' => $rows, 'mapped_count' => $rows->where('mapped', true)->count(),
        ]);
    }
}
