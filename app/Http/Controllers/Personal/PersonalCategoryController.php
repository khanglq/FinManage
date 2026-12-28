<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\Concerns\ResolvesPersonalFinanceScope;
use App\Models\Category;
use App\Models\SubCategory;
use App\Services\Categories\CategoryTreeService;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PersonalCategoryController extends Controller
{
    use ResolvesPersonalFinanceScope;

    public function __construct(private readonly CategoryTreeService $categoryTree) {}

    public function index(Request $request): Response
    {
        $scope = $this->personalScope($request);

        return Inertia::render('Personal/Categories/Index', [
            'scope' => ['id' => $scope->id, 'type' => $scope->type->value],
            'categories' => Category::query()
                ->forFinanceScope($scope)
                ->with(['subCategories' => fn ($query) => $query
                    ->forFinanceScope($scope)
                    ->orderBy('sort_order')
                    ->orderBy('name')])
                ->orderBy('type')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $scope = $this->personalScope($request);

        Category::create([
            ...$this->validatedCategory($request, $scope->id),
            'finance_scope_id' => $scope->id,
            'project_id' => null,
        ]);

        return back()->with('success', __('lang.category_created'));
    }

    public function update(Request $request, Category $category): RedirectResponse
    {
        $scope = $this->personalScope($request);

        $this->personalCategory($request, $category)->update($this->validatedCategory($request, $scope->id, $category));

        return back()->with('success', __('lang.category_updated'));
    }

    public function destroy(Request $request, Category $category): RedirectResponse
    {
        $category = $this->personalCategory($request, $category);

        if ($category->subCategories()->exists()) {
            return back()->with('error', __('lang.category_delete_blocked'));
        }

        $category->delete();

        return back()->with('success', __('lang.category_deleted'));
    }

    public function storeSubCategory(Request $request): RedirectResponse
    {
        $scope = $this->personalScope($request);
        app(ScopeWriteFence::class)->run([(int) $scope->id], function () use ($request, $scope): void {
            $data = $this->validatedSubCategory($request, $scope->id);
            $tree = $this->categoryTree->resolveDepthAndPath((int) $data['category_id'], $data['parent_id'] ?? null);
            $subCategory = SubCategory::create([
                ...$data,
                ...$tree,
                'finance_scope_id' => $scope->id,
                'project_id' => null,
            ]);
            $this->categoryTree->finalizePath($subCategory);
        });

        return back()->with('success', __('lang.sub_category_created'));
    }

    public function updateSubCategory(Request $request, SubCategory $subCategory): RedirectResponse
    {
        $scope = $this->personalScope($request);
        app(ScopeWriteFence::class)->run([(int) $scope->id], function () use ($request, $scope, $subCategory): void {
            $subCategory = $this->personalSubCategory($request, $subCategory->refresh());
            $data = $this->validatedSubCategory($request, $scope->id, $subCategory);
            $tree = $this->categoryTree->resolveDepthAndPath((int) $data['category_id'], $data['parent_id'] ?? null, $subCategory);
            $subCategory->update([...$data, ...$tree]);
            $this->categoryTree->rebuildSubtreePaths($subCategory->refresh());
        });

        return back()->with('success', __('lang.sub_category_updated'));
    }

    public function destroySubCategory(Request $request, SubCategory $subCategory): RedirectResponse
    {
        $this->personalSubCategory($request, $subCategory)->delete();

        return back()->with('success', __('lang.sub_category_deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedCategory(Request $request, int $scopeId, ?Category $category = null): array
    {
        return $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('categories')
                    ->where('finance_scope_id', $scopeId)
                    ->where('type', $request->input('type'))
                    ->ignore($category?->id),
            ],
            'type' => ['required', Rule::in(['income', 'expense'])],
            'description' => ['nullable', 'string'],
            'color' => ['nullable', 'string', 'max:32'],
            'icon' => ['nullable', 'string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedSubCategory(Request $request, int $scopeId, ?SubCategory $subCategory = null): array
    {
        return $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->where('finance_scope_id', $scopeId)],
            'parent_id' => ['nullable', 'integer', Rule::exists('sub_categories', 'id')->where('finance_scope_id', $scopeId)],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('sub_categories')
                    ->where('finance_scope_id', $scopeId)
                    ->where('category_id', $request->input('category_id'))
                    ->ignore($subCategory?->id),
            ],
            'description' => ['nullable', 'string'],
            'color' => ['nullable', 'string', 'max:32'],
            'icon' => ['nullable', 'string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
