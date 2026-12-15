<?php

namespace App\Http\Controllers\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Services\Categories\CategoryTreeService;
use App\Services\Finance\MoneyAmountPrecision;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrganizationFinanceSetupController extends Controller
{
    public function account(Request $request, FinanceScope $organization): RedirectResponse
    {
        $this->authorizeOwner($request, $organization);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'currency' => ['required', Rule::in(['VND', 'USD'])],
            'opening_balance' => ['required', 'numeric', 'decimal:0,3'],
            'finance_scope_id' => ['prohibited'],
            'project_id' => ['prohibited'],
        ]);
        app(MoneyAmountPrecision::class)->assertAllowed($data['opening_balance'], $data['currency'], 'opening_balance');
        DB::transaction(function () use ($request, $organization, $data): void {
            $organization = FinanceScope::query()->lockForUpdate()->findOrFail($organization->id);
            $this->authorizeOwner($request, $organization);
            Account::create([
                ...$data,
                'created_by_user_id' => $request->user()->id,
                'finance_scope_id' => $organization->id,
                'project_id' => null,
                'is_active' => true,
            ]);
        });

        return back()->with('success', __('lang.account_created'));
    }

    public function category(Request $request, FinanceScope $organization): RedirectResponse
    {
        $this->authorizeOwner($request, $organization);
        $data = $request->validate([
            'category_name' => ['required', 'string', 'max:255', Rule::unique('categories', 'name')
                ->where('finance_scope_id', $organization->id)->where('type', $request->input('type'))],
            'leaf_name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(['income', 'expense'])],
            'finance_scope_id' => ['prohibited'],
            'project_id' => ['prohibited'],
        ]);
        DB::transaction(function () use ($request, $organization, $data): void {
            $organization = FinanceScope::query()->lockForUpdate()->findOrFail($organization->id);
            $role = $this->authorizeOwner($request, $organization);
            $category = Category::create([
                'finance_scope_id' => $organization->id, 'project_id' => null,
                'name' => $data['category_name'], 'type' => $data['type'], 'is_active' => true,
            ]);
            $tree = app(CategoryTreeService::class)->resolveDepthAndPath($category->id, null);
            $leaf = SubCategory::create([
                ...$tree, 'finance_scope_id' => $organization->id, 'project_id' => null,
                'category_id' => $category->id, 'name' => $data['leaf_name'], 'is_active' => true,
            ]);
            app(CategoryTreeService::class)->finalizePath($leaf);
            RoleCategoryPermission::query()->firstOrCreate(['role_id' => $role->id, 'category_id' => $category->id]);
        });

        return back()->with('success', __('lang.category_created'));
    }

    public function canSetup(Request $request, FinanceScope $organization): bool
    {
        return $this->ownerRole($request, $organization) !== null;
    }

    private function authorizeOwner(Request $request, FinanceScope $organization): Role
    {
        $role = $this->ownerRole($request, $organization);
        abort_unless($role, 403);

        return $role;
    }

    private function ownerRole(Request $request, FinanceScope $organization): ?Role
    {
        $user = $request->user();
        if (! $user || $organization->status !== 'active') {
            return null;
        }
        $member = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
            ->where('user_id', $user->id)->where('status', 'active')->exists();
        if ((int) $organization->owner_user_id !== (int) $user->id || ! $member
            || ! app(PermissionProvider::class)->canInScope($user, $organization, 'transactions.create')
            || ! app(PermissionProvider::class)->canInScope($user, $organization, 'categories.update')) {
            return null;
        }
        $role = Role::query()->where('finance_scope_id', $organization->id)->where('name', 'organization-owner')
            ->where('slug', "organization-{$organization->id}-owner")->first();
        if (! $role) {
            return null;
        }
        $assignees = app(\App\Infrastructure\Auth\SpatiePermissionAssignments::class)->roleAssignees($organization, $role, $user);

        return $assignees === [(int) $user->id] ? $role : null;
    }
}
