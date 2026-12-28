<?php

namespace App\Http\Controllers\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\CategoryScopeNormalizer;
use App\Services\Auth\CategoryScopeService;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class TeamCategoryPermissionController extends Controller
{
    public function index(Request $request, FinanceScope $team): Response
    {
        $allowed = app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::team($team));
        $categoryIds = $allowed->categoryIds();
        $leafIds = $allowed->allowedSubCategoryIds();
        $ancestors = SubCategory::query()->where('finance_scope_id', $team->id)->whereIn('id', $leafIds)
            ->pluck('path')->flatMap(fn ($path) => array_map('intval', array_filter(explode('/', (string) $path), 'ctype_digit')))->all();
        $visibleIds = array_values(array_unique([...$leafIds, ...$ancestors]));
        $actorRoles = array_map('intval', app(PermissionProvider::class)->roleIdsForUserInScope($request->user(), $team));
        $tree = Category::query()->where('finance_scope_id', $team->id)
            ->where(fn ($query) => $query->whereIn('id', $categoryIds)
                ->orWhereHas('subCategories', fn ($sub) => $sub->whereIn('id', $visibleIds)))
            ->with(['subCategories' => fn ($query) => $query->whereIn('id', $visibleIds)
                ->with(['children' => fn ($children) => $children->whereIn('id', $visibleIds)
                    ->with(['children' => fn ($grandchildren) => $grandchildren->whereIn('id', $visibleIds)])])])
            ->orderBy('type')->orderBy('name')->get();
        $markNode = function ($node) use (&$markNode, $leafIds): void {
            $node->setAttribute('grantable', in_array((int) $node->id, $leafIds, true));
            if ($node->relationLoaded('children')) {
                $node->children->each($markNode);
            }
        };
        $tree->each(function ($category) use ($categoryIds, $markNode): void {
            $category->setAttribute('grantable', in_array((int) $category->id, $categoryIds, true));
            $category->subCategories->each($markNode);
        });
        $roles = Role::query()->where('finance_scope_id', $team->id)->with('categoryPermissions')->orderBy('name')->get()
            ->map(fn (Role $role) => [
                'id' => $role->id, 'name' => $role->name, 'display_name' => $role->display_name,
                'can_edit' => $team->status === 'active' && ! in_array((int) $role->id, $actorRoles, true)
                    && ! $role->categoryPermissions->contains(fn ($grant) => ! $this->isHistoricalGrant($grant, $team) && ($grant->category_id
                        ? ! in_array((int) $grant->category_id, $categoryIds, true)
                        : ! in_array((int) $grant->sub_category_id, $leafIds, true))),
                'category_scope' => $role->categoryPermissions->filter(fn ($grant) => $grant->category_id
                    ? in_array((int) $grant->category_id, $categoryIds, true)
                    : in_array((int) $grant->sub_category_id, $leafIds, true))
                    ->map(fn ($grant) => ['type' => $grant->category_id ? 'category' : 'sub_category',
                        'id' => (int) ($grant->category_id ?: $grant->sub_category_id)])->values(),
            ]);

        return Inertia::render('Teams/CategoryPermissions', [
            'team' => $team->only(['id', 'name', 'code']), 'roles' => $roles, 'categoryTree' => $tree,
        ]);
    }

    public function update(Request $request, FinanceScope $team, Role $role): RedirectResponse
    {
        $data = $request->validate(['category_scope' => ['present', 'array'],
            'category_scope.*.type' => ['required', Rule::in(['category', 'sub_category'])],
            'category_scope.*.id' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($request, $team, $role, $data): void {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            abort_unless($team->type === FinanceScopeType::Team && $team->status === 'active', 404);
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($request->user(), (int) $team->id, 'category_scope');
            $member = $team->members()->where('user_id', $request->user()->id)->where('status', 'active')->exists();
            $active = User::query()->whereKey($request->user()->id)->where('status', 'active')->exists();
            abort_unless($member && $active && app(ScopedPermissionReadLock::class)->allows($request->user(), $team, 'teams.members.manage'), 403);
            $role = Role::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($role->id);
            $actorRoles = app(PermissionProvider::class)->roleIdsForUserInScope($request->user(), $team);
            if (in_array((int) $role->id, array_map('intval', $actorRoles), true)) {
                throw ValidationException::withMessages(['category_scope' => __('lang.role_scope_in_use_cannot_change')]);
            }
            $allowed = app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::team($team));
            $categoryIds = $allowed->categoryIds();
            $leafIds = $allowed->allowedSubCategoryIds();
            foreach ($data['category_scope'] as $node) {
                $ids = $node['type'] === 'category' ? $categoryIds : $leafIds;
                if (! in_array((int) $node['id'], $ids, true)) {
                    throw ValidationException::withMessages(['category_scope' => __('lang.sub_category_out_of_scope')]);
                }
            }
            $selection = app(CategoryScopeNormalizer::class)->normalize($data['category_scope'], FinanceContext::team($team));
            $next = collect($selection->nodes())->map(fn ($node) => $node['type'].':'.$node['id'])->all();
            $current = RoleCategoryPermission::query()->where('role_id', $role->id)->orderBy('id')->lockForUpdate()->get();
            if ($current->contains(fn ($grant) => ! $this->isHistoricalGrant($grant, $team) && ($grant->category_id
                ? ! in_array((int) $grant->category_id, $categoryIds, true)
                : ! in_array((int) $grant->sub_category_id, $leafIds, true)))) {
                throw ValidationException::withMessages(['category_scope' => __('lang.role_scope_outside_management')]);
            }
            foreach ($current as $grant) {
                if ($this->isHistoricalGrant($grant, $team)) {
                    continue;
                }
                $type = $grant->category_id ? 'category' : 'sub_category';
                $id = (int) ($grant->category_id ?: $grant->sub_category_id);
                $permitted = in_array($id, $type === 'category' ? $categoryIds : $leafIds, true);
                if ($permitted && ! in_array($type.':'.$id, $next, true)) {
                    $grant->delete();
                }
            }
            foreach ($selection->nodes() as $node) {
                RoleCategoryPermission::query()->firstOrCreate(['role_id' => $role->id,
                    $node['type'] === 'category' ? 'category_id' : 'sub_category_id' => $node['id']]);
            }
        });

        return back()->with('success', __('lang.role_updated'));
    }

    private function isHistoricalGrant(RoleCategoryPermission $grant, FinanceScope $team): bool
    {
        if ($grant->category_id) {
            return Category::withTrashed()->where('finance_scope_id', $team->id)->whereKey($grant->category_id)
                ->whereNotNull('deleted_at')->exists();
        }

        $leaf = SubCategory::withTrashed()->where('finance_scope_id', $team->id)->with('category')->find($grant->sub_category_id);

        return $leaf !== null && ($leaf->trashed() || $leaf->category?->trashed());
    }
}
