<?php

namespace Tests\Feature\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Category;
use App\Models\FinanceCategoryMapping;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectMappingStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_mapping_status_only_reports_current_granted_project_leaves(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $user->id, 'name' => 'Mapping project', 'code' => 'MAP-STATUS']);
        $role = Role::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'name' => 'map-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('reports.categories.view');
        FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $project->financeScope, $role->id);
        $category = Category::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'name' => 'Visible', 'type' => 'expense', 'is_active' => true]);
        $mapped = SubCategory::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'category_id' => $category->id, 'name' => 'Current', 'is_active' => true]);
        $future = SubCategory::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'category_id' => $category->id, 'name' => 'Future', 'is_active' => true]);
        $hidden = SubCategory::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'category_id' => $category->id, 'name' => 'Hidden', 'is_active' => true]);
        $parent = SubCategory::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'category_id' => $category->id, 'name' => 'Inactive parent', 'is_active' => false]);
        $orphanLeaf = SubCategory::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'category_id' => $category->id, 'parent_id' => $parent->id, 'path' => '/'.$parent->id.'/999/', 'name' => 'Inactive ancestor leaf', 'is_active' => true]);
        foreach ([$mapped, $future, $orphanLeaf] as $leaf) RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
        $org = $project->financeScope->parent;
        $org->forceFill(['business_timezone' => 'Asia/Ho_Chi_Minh'])->save();
        $targetCategory = Category::create(['finance_scope_id' => $org->id, 'name' => 'Private organization category', 'type' => 'expense', 'is_active' => true]);
        $target = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $targetCategory->id, 'name' => 'Private target', 'is_active' => true]);
        foreach ([[$mapped, now()->subDay()->toDateString()], [$future, now()->addDay()->toDateString()], [$hidden, null]] as [$leaf, $start]) {
            FinanceCategoryMapping::create(['source_sub_category_id' => $leaf->id, 'target_scope_id' => $org->id, 'target_sub_category_id' => $target->id, 'mapping_type' => 'default', 'allocation_percent' => 100, 'priority' => 0, 'effective_from' => $start, 'created_by_user_id' => $user->id]);
        }
        FinanceCategoryMapping::create(['source_sub_category_id' => $future->id, 'target_scope_id' => $org->id, 'target_sub_category_id' => $target->id, 'mapping_type' => 'default', 'allocation_percent' => 100, 'priority' => 0, 'effective_to' => now()->subDay()->toDateString(), 'created_by_user_id' => $user->id]);
        $url = '/projects/MAP-STATUS/mapping-status';
        $this->actingAs($user)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Projects/MappingStatus')->has('rows', 2)
            ->where('rows.0.name', 'Current')->where('rows.0.mapped', true)
            ->where('rows.1.name', 'Future')->where('rows.1.mapped', false)
            ->missing('rows.0.target')->where('mapped_count', 1));
        $org->forceFill(['business_timezone' => null])->save();
        $this->get($url)->assertStatus(409);
        $org->forceFill(['business_timezone' => 'Asia/Ho_Chi_Minh'])->save();
        $role->revokePermissionTo('reports.categories.view');
        $this->get($url)->assertForbidden();
    }
}
