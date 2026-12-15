<?php

namespace Tests\Feature\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProjectCategoryScopeAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $leafOnly = false): array
    {
        $this->seed(PermissionSeeder::class);
        $tag = (string) Str::uuid();
        $owner = User::factory()->create(['status' => 'active', 'email' => 'owner-'.$tag.'@b06.test']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'B06 '.$tag, 'code' => 'B06-'.substr($tag, 0, 8)])->refresh();
        $scope = $project->financeScope;
        $actor = User::factory()->create(['status' => 'active', 'email' => $tag.'@b06.test']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'name' => 'b06-'.$tag,
            'slug' => 'b06-'.$tag, 'guard_name' => 'web', 'is_system' => false]);
        $role->givePermissionTo(['projects.view', 'projects.roles.manage', 'categories.view', 'categories.create', 'categories.update']);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($actor, $scope, $role->id);
        $allowed = Category::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'name' => 'visible-'.$tag, 'type' => 'expense', 'is_active' => true]);
        $secret = Category::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'name' => 'secret-'.$tag, 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'category_id' => $allowed->id,
            'name' => 'visible-leaf-'.$tag, 'depth' => 1, 'path' => '/v-'.$tag.'/', 'is_active' => true]);
        SubCategory::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'category_id' => $allowed->id,
            'name' => 'secret-leaf-'.$tag, 'depth' => 1, 'path' => '/s-'.$tag.'/', 'is_active' => true]);
        RoleCategoryPermission::create(['role_id' => $role->id, ...($leafOnly ? ['sub_category_id' => $leaf->id] : ['category_id' => $allowed->id])]);

        return compact('tag', 'project', 'actor', 'role', 'allowed', 'secret', 'leaf');
    }

    public function test_project_category_and_role_tree_hide_ungranted_categories(): void
    {
        $f = $this->fixture();
        $base = '/projects/'.$f['project']->code;
        $this->actingAs($f['actor'])->get($base.'/categories')->assertOk()->assertSee('visible-'.$f['tag'])->assertDontSee('secret-'.$f['tag']);
        $this->get($base.'/roles')->assertOk()->assertSee('visible-'.$f['tag'])->assertDontSee('secret-'.$f['tag']);
    }

    public function test_project_category_update_rejects_ungranted_category(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['actor'])->putJson('/projects/'.$f['project']->code.'/categories/'.$f['secret']->id,
            ['name' => 'changed-'.$f['tag'], 'type' => 'expense'])->assertNotFound();
        $this->assertSame('secret-'.$f['tag'], $f['secret']->fresh()->name);
    }

    public function test_project_role_creation_cannot_grant_outside_actor_scope(): void
    {
        $f = $this->fixture();
        $name = 'blocked-'.$f['tag'];
        $this->actingAs($f['actor'])->postJson('/projects/'.$f['project']->code.'/roles', [
            'name' => $name, 'display_name' => $name, 'permissions' => [],
            'category_scope' => [['type' => 'category', 'id' => $f['secret']->id]],
        ])->assertUnprocessable()->assertJsonValidationErrors('category_scope');
        $this->assertDatabaseMissing('roles', ['name' => $name]);
    }

    public function test_project_grant_of_one_leaf_hides_its_sibling_in_both_trees(): void
    {
        $f = $this->fixture(true);
        $base = '/projects/'.$f['project']->code;
        $this->actingAs($f['actor'])->get($base.'/categories')->assertOk()->assertSee('visible-leaf-'.$f['tag'])->assertDontSee('secret-leaf-'.$f['tag']);
        $this->get($base.'/roles')->assertOk()->assertSee('visible-leaf-'.$f['tag'])->assertDontSee('secret-leaf-'.$f['tag']);
    }

    public function test_new_project_category_is_granted_to_creator_role(): void
    {
        $f = $this->fixture();
        $name = 'new-'.$f['tag'];
        $this->actingAs($f['actor'])->postJson('/projects/'.$f['project']->code.'/categories',
            ['name' => $name, 'type' => 'expense', 'is_active' => true])->assertRedirect()->assertSessionHasNoErrors();
        $category = Category::query()->where('project_id', $f['project']->id)->where('name', $name)->firstOrFail();
        $this->assertDatabaseHas('role_category_permissions', ['role_id' => $f['role']->id, 'category_id' => $category->id]);
    }

    public function test_edit_role_with_hidden_grant_stops_before_mutating_permissions(): void
    {
        $f = $this->fixture();
        $target = Role::create(['finance_scope_id' => $f['project']->finance_scope_id, 'project_id' => $f['project']->id,
            'name' => 'target-'.$f['tag'], 'slug' => 'target-'.$f['tag'], 'guard_name' => 'web', 'is_system' => false]);
        RoleCategoryPermission::create(['role_id' => $target->id, 'category_id' => $f['secret']->id]);
        $service = \Mockery::mock(RolePermissionService::class);
        $service->shouldReceive('update')->andThrow(new \RuntimeException('Mutation should not be reached'));
        $this->app->instance(RolePermissionService::class, $service);
        $this->actingAs($f['actor'])->patchJson('/projects/'.$f['project']->code.'/roles/'.$target->id, [
            'name' => $target->name, 'display_name' => $target->name, 'permissions' => [], 'category_scope' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('category_scope');
        $this->assertDatabaseHas('role_category_permissions', ['role_id' => $target->id, 'category_id' => $f['secret']->id]);
    }

    public function test_project_deep_leaf_keeps_ancestors_and_hides_ungranted_branch(): void
    {
        $f = $this->fixture();
        $scopeId = $f['project']->finance_scope_id;
        $category = Category::create(['finance_scope_id' => $scopeId, 'project_id' => $f['project']->id,
            'name' => 'root-'.$f['tag'], 'type' => 'expense', 'is_active' => true]);
        $root = SubCategory::create(['finance_scope_id' => $scopeId, 'project_id' => $f['project']->id,
            'category_id' => $category->id, 'name' => 'parent-'.$f['tag'], 'depth' => 1, 'path' => '/pending/', 'is_active' => true]);
        $root->update(['path' => '/'.$root->id.'/']);
        $middle = SubCategory::create(['finance_scope_id' => $scopeId, 'project_id' => $f['project']->id,
            'category_id' => $category->id, 'parent_id' => $root->id, 'name' => 'middle-'.$f['tag'],
            'depth' => 2, 'path' => '/pending/', 'is_active' => true]);
        $middle->update(['path' => '/'.$root->id.'/'.$middle->id.'/']);
        $leaf = SubCategory::create(['finance_scope_id' => $scopeId, 'project_id' => $f['project']->id,
            'category_id' => $category->id, 'parent_id' => $middle->id, 'name' => 'deep-'.$f['tag'],
            'depth' => 3, 'path' => '/pending/', 'is_active' => true]);
        $leaf->update(['path' => '/'.$root->id.'/'.$middle->id.'/'.$leaf->id.'/']);
        SubCategory::create(['finance_scope_id' => $scopeId, 'project_id' => $f['project']->id,
            'category_id' => $category->id, 'parent_id' => $root->id, 'name' => 'hidden-sibling-'.$f['tag'],
            'depth' => 2, 'path' => '/'.$root->id.'/hidden/', 'is_active' => true]);
        RoleCategoryPermission::create(['role_id' => $f['role']->id, 'sub_category_id' => $leaf->id]);
        $base = '/projects/'.$f['project']->code;
        foreach (['/categories', '/roles'] as $page) {
            $this->actingAs($f['actor'])->get($base.$page)->assertOk()->assertSee('parent-'.$f['tag'])
                ->assertSee('middle-'.$f['tag'])->assertSee('deep-'.$f['tag'])->assertDontSee('hidden-sibling-'.$f['tag']);
        }
    }

    public function test_project_role_cannot_grant_actions_actor_does_not_have(): void
    {
        $f = $this->fixture();
        $name = 'action-'.$f['tag'];
        $this->actingAs($f['actor'])->postJson('/projects/'.$f['project']->code.'/roles', [
            'name' => $name, 'display_name' => $name, 'permissions' => ['accounts.delete'], 'category_scope' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('permissions');
        $this->assertDatabaseMissing('roles', ['name' => $name]);
    }
}
