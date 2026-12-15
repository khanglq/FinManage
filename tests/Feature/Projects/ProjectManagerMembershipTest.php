<?php

namespace Tests\Feature\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProjectManagerMembershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_active_project_members_count_as_other_managers(): void
    {
        $this->seed(PermissionSeeder::class);
        $tag = (string) Str::uuid();
        $owner = User::factory()->create(['status' => 'active', 'email' => 'owner-'.$tag.'@b06.test']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'B06 '.$tag, 'code' => 'MGR-'.substr($tag, 0, 8)])->refresh();
        $scope = $project->financeScope;
        $candidate = User::factory()->create(['status' => 'active', 'email' => 'candidate-'.$tag.'@b06.test']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'name' => 'b06-manager-'.$tag, 'guard_name' => 'web']);
        $role->givePermissionTo('projects.roles.manage');
        app(PermissionProvider::class)->assignRole($candidate, $scope, $role->id);
        $service = app(RolePermissionService::class);
        $this->assertFalse($service->anotherActiveProjectManagerExists($project), 'A role without membership must not count.');
        $member = FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $candidate->id, 'status' => 'removed']);
        $this->assertFalse($service->anotherActiveProjectManagerExists($project), 'A removed member must not count.');
        $member->update(['status' => 'active']);
        $this->assertTrue($service->anotherActiveProjectManagerExists($project));
        $this->assertFalse($service->anotherActiveProjectManagerExists($project, excludingUser: $candidate));
        $this->assertFalse($service->anotherActiveProjectManagerExists($project, excludingRole: $role));
    }
}
