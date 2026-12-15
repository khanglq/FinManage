<?php

namespace Tests\Feature\Projects;

use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProjectRoleSlugTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_role_requires_an_explicit_matching_scope(): void
    {
        $owner = User::factory()->create();
        $first = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'First', 'code' => 'scope-a'])->refresh();
        $second = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Second', 'code' => 'scope-b'])->refresh();
        foreach ([null, $second->finance_scope_id] as $scopeId) {
            try {
                Role::create(['project_id' => $first->id, 'finance_scope_id' => $scopeId,
                    'name' => 'invalid-project-role', 'guard_name' => 'web']);
                $this->fail('Project roles must specify the scope belonging to their project.');
            } catch (\LogicException $exception) {
                $this->assertSame('Project role must use its explicit project finance scope.', $exception->getMessage());
            }
        }
        $this->assertDatabaseMissing('roles', ['name' => 'invalid-project-role']);
    }

    public function test_role_name_can_be_reused_in_different_projects(): void
    {
        $tag = (string) Str::uuid();
        $owner = User::factory()->create(['status' => 'active', 'email' => 'owner-'.$tag.'@b06.test']);
        $first = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'First '.$tag, 'code' => 'PSA-'.substr($tag, 0, 8)])->refresh();
        $second = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Second '.$tag, 'code' => 'PSB-'.substr($tag, 0, 8)])->refresh();
        $name = 'b06-role-'.$tag;
        $data = ['name' => $name, 'display_name' => $name, 'permissions' => [], 'category_scope' => []];
        $service = app(RolePermissionService::class);
        $one = $service->createForProject($first, $data);
        $two = $service->createForProject($second, $data);
        $this->assertSame($name, $one->name);
        $this->assertSame($name, $two->name);
        $this->assertNotSame($one->slug, $two->slug);
        $updated = $service->update($one, [...$data, 'display_name' => 'Updated']);
        $this->assertSame('Updated', $updated->display_name);
        $this->assertNotSame($updated->slug, $two->slug);
    }
}
