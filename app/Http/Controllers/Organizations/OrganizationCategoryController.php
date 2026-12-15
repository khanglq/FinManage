<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\CategoryController;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

class OrganizationCategoryController extends Controller
{
    public function __construct(private readonly CategoryController $categories) {}

    public function index(Request $request, FinanceScope $organization): Response
    {
        return $this->categories->index($request);
    }

    public function store(Request $request, FinanceScope $organization): RedirectResponse
    {
        return $this->categories->store($request);
    }

    public function update(Request $request, FinanceScope $organization, Category $category): RedirectResponse
    {
        return $this->categories->update($request, $category);
    }

    public function destroy(Request $request, FinanceScope $organization, Category $category): RedirectResponse
    {
        return $this->categories->destroy($request, $category);
    }

    public function storeSubCategory(Request $request, FinanceScope $organization): RedirectResponse
    {
        return $this->categories->storeSubCategory($request);
    }

    public function updateSubCategory(Request $request, FinanceScope $organization, SubCategory $subCategory): RedirectResponse
    {
        return $this->categories->updateSubCategory($request, $subCategory);
    }

    public function destroySubCategory(Request $request, FinanceScope $organization, SubCategory $subCategory): RedirectResponse
    {
        return $this->categories->destroySubCategory($request, $subCategory);
    }
}
