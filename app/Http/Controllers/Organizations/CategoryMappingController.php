<?php

namespace App\Http\Controllers\Organizations;

use App\Enums\FinanceScopeType;
use App\Http\Controllers\Controller;
use App\Models\FinanceCategoryMapping;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\SubCategory;
use App\Services\Reports\CategoryMappingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CategoryMappingController extends Controller
{
    public function __construct(
        private readonly CategoryMappingService $categoryMappingService,
    ) {}

    public function dateResolution(Request $request): \Illuminate\Http\JsonResponse
    {
        $organization = $this->resolveOrganization($request);
        $data = $request->validate(['scope_settings_version' => ['required', 'integer', 'min:0'],
            'date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i:s']]);
        return app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $organization->id], function () use ($request, $organization, $data) {
            $scope = app(\App\Services\Organizations\OrganizationMemberAccessGuard::class)->lock($request->user(), $organization, 'categories.update');
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $scope->id, $data['scope_settings_version']);
            try {
                $zone = (string) $scope->business_timezone;
                $midnights = \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, '00:00:00');
                if (count($midnights) > 1 && $data['time'] !== '00:00:00') {
                    throw \Illuminate\Validation\ValidationException::withMessages(['time' => __('lang.scope_date_choice_repeated_time')]);
                }
                return response()->json(['timezone' => $zone,
                    'date_exists' => \App\Services\Scopes\LocalDateAnchor::dateHasInstants($data['date'], $zone),
                    'midnight_candidates' => $midnights,
                    'candidates' => \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, $data['time'])]);
            } catch (\InvalidArgumentException) {
                throw \Illuminate\Validation\ValidationException::withMessages(['date' => __('lang.business_timezone_unknown')]);
            }
        }, didWrite: static fn (): bool => false);
    }

    public function index(Request $request): Response
    {
        $organization = $this->resolveOrganization($request);
        $projects = Project::query()
            ->whereHas('financeScope', fn ($query) => $query->where('parent_scope_id', $organization->id))
            ->where('status', '!=', 'archived')
            ->orderBy('name')
            ->get(['id', 'finance_scope_id', 'name', 'code', 'status']);

        return Inertia::render('Organizations/CategoryMappings', [
            'organization' => [
                'id' => $organization->id,
                'name' => $organization->name,
                'code' => $organization->code,
                'settings_version' => (int) $organization->settings_version,
                'routes' => $this->organizationRoutes($organization),
            ],
            'projects' => $projects->map(fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'status' => $project->status,
                'finance_scope_id' => $project->finance_scope_id,
            ])->values(),
            'source_sub_categories' => $this->sourceSubCategories($projects->pluck('finance_scope_id')->all()),
            'target_sub_categories' => $this->targetSubCategories((int) $organization->id),
            'mappings' => $this->mappings((int) $organization->id),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        $data = $request->validate([
            'source_sub_category_id' => ['required', 'integer', 'exists:sub_categories,id'],
            'target_sub_category_id' => ['required', 'integer', 'exists:sub_categories,id'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'date_resolutions' => ['sometimes', 'array:effective_from,effective_to'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'scope_settings_version' => ['nullable', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $data['scope_settings_version'] = $data['scope_settings_version'] ?? null;

        $this->categoryMappingService->createMapping(
            SubCategory::query()->findOrFail($data['source_sub_category_id']),
            $organization,
            SubCategory::query()->findOrFail($data['target_sub_category_id']),
            $request->user(),
            $data,
        );

        return back()->with('success', __('lang.category_mapping_created'));
    }

    public function update(Request $request): RedirectResponse
    {
        $mapping = $this->resolveMapping($request);
        $organization = $this->resolveOrganization($request);
        abort_unless((int) $mapping->target_scope_id === (int) $organization->id, 404);

        $data = $request->validate([
            'target_sub_category_id' => ['required', 'integer', 'exists:sub_categories,id'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'date_resolutions' => ['sometimes', 'array:effective_from,effective_to'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'scope_settings_version' => ['nullable', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $data['scope_settings_version'] = $data['scope_settings_version'] ?? null;

        $this->categoryMappingService->updateMapping(
            $mapping,
            SubCategory::query()->findOrFail($data['target_sub_category_id']),
            $request->user(),
            $data,
        );

        return back()->with('success', __('lang.category_mapping_updated'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $mapping = $this->resolveMapping($request);
        $organization = $this->resolveOrganization($request);
        abort_unless((int) $mapping->target_scope_id === (int) $organization->id, 404);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $this->categoryMappingService->deleteMapping($mapping, $request->user(), $data['reason'] ?? null);

        return back()->with('success', __('lang.category_mapping_deleted'));
    }

    /**
     * @param  array<int, int|string>  $scopeIds
     * @return array<int, array<string, mixed>>
     */
    private function sourceSubCategories(array $scopeIds): array
    {
        return SubCategory::query()
            ->whereIn('finance_scope_id', $scopeIds)
            ->with(['category', 'project'])
            ->orderBy('project_id')
            ->orderBy('name')
            ->get()
            ->map(fn (SubCategory $subCategory): array => [
                'id' => $subCategory->id,
                'name' => $subCategory->name,
                'display_name' => trim(($subCategory->project?->code ?? $subCategory->project?->name ?? 'Project')
                    .' / '.($subCategory->category?->name ?? '')
                    .' / '.$subCategory->name),
                'project_id' => $subCategory->project_id,
                'category' => $subCategory->category ? [
                    'id' => $subCategory->category->id,
                    'name' => $subCategory->category->name,
                    'type' => $subCategory->category->type,
                ] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function targetSubCategories(int $organizationScopeId): array
    {
        return SubCategory::query()
            ->where('finance_scope_id', $organizationScopeId)
            ->with('category')
            ->orderBy('name')
            ->get()
            ->map(fn (SubCategory $subCategory): array => [
                'id' => $subCategory->id,
                'name' => $subCategory->name,
                'display_name' => trim(($subCategory->category?->name ?? '').' / '.$subCategory->name),
                'category' => $subCategory->category ? [
                    'id' => $subCategory->category->id,
                    'name' => $subCategory->category->name,
                    'type' => $subCategory->category->type,
                ] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function mappings(int $organizationScopeId): array
    {
        return FinanceCategoryMapping::query()
            ->where('target_scope_id', $organizationScopeId)
            ->with(['sourceSubCategory.category', 'sourceSubCategory.project', 'targetSubCategory.category'])
            ->orderBy('source_sub_category_id')
            ->get()
            ->map(fn (FinanceCategoryMapping $mapping): array => [
                'id' => $mapping->id,
                'source_sub_category_id' => $mapping->source_sub_category_id,
                'target_sub_category_id' => $mapping->target_sub_category_id,
                'mapping_type' => $mapping->mapping_type,
                'allocation_percent' => $mapping->allocation_percent,
                'effective_from' => $mapping->effective_from?->toDateString(),
                'effective_to' => $mapping->effective_to?->toDateString(),
                'source' => $mapping->sourceSubCategory ? [
                    'id' => $mapping->sourceSubCategory->id,
                    'name' => $mapping->sourceSubCategory->name,
                    'project' => $mapping->sourceSubCategory->project ? [
                        'id' => $mapping->sourceSubCategory->project->id,
                        'name' => $mapping->sourceSubCategory->project->name,
                        'code' => $mapping->sourceSubCategory->project->code,
                    ] : null,
                    'category' => $mapping->sourceSubCategory->category?->name,
                ] : null,
                'target' => $mapping->targetSubCategory ? [
                    'id' => $mapping->targetSubCategory->id,
                    'name' => $mapping->targetSubCategory->name,
                    'category' => $mapping->targetSubCategory->category?->name,
                ] : null,
            ])
            ->values()
            ->all();
    }

    private function resolveMapping(Request $request): FinanceCategoryMapping
    {
        $mapping = $request->route('mapping');

        return $mapping instanceof FinanceCategoryMapping ? $mapping : FinanceCategoryMapping::query()->findOrFail($mapping);
    }

    private function resolveOrganization(Request $request): FinanceScope
    {
        $organization = $request->route('organization');

        abort_unless($organization instanceof FinanceScope && $organization->type === FinanceScopeType::Organization, 404);

        return $organization;
    }

    /**
     * @return array<string, string>
     */
    private function organizationRoutes(FinanceScope $organization): array
    {
        $basePath = "/organizations/{$organization->code}";

        return [
            'category_mappings' => "{$basePath}/category-mappings",
            'roll_up_report' => "{$basePath}/roll-up-report",
            'transaction_category_overrides' => "{$basePath}/transaction-category-overrides",
        ];
    }
}
