<?php

namespace Tests\Feature\Invitations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScopeMember;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Str;

trait CreatesProjectInvitationFixture
{
    private function createProjectInvitationFixture(): array
    {
        Permission::query()->firstOrCreate(['name'=>'projects.members.manage', 'guard_name'=>'web']);
        $manager = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $manager->id, 'name' => 'W02 Project', 'code' => 'W02-'.Str::random(18)])->refresh();
        $scope = $project->financeScope;
        $managerRole = Role::create(['project_id'=>$project->id, 'finance_scope_id'=>$scope->id, 'name'=>'manager-'.Str::random(10), 'guard_name'=>'web']);
        $managerRole->givePermissionTo('projects.members.manage');
        FinanceScopeMember::create(['finance_scope_id'=>$scope->id, 'user_id'=>$manager->id, 'status'=>'active', 'joined_at'=>now()]);
        app(PermissionProvider::class)->assignRole($manager, $scope, $managerRole->id);
        $role = Role::create(['project_id'=>$project->id, 'finance_scope_id'=>$scope->id, 'name'=>'invitee-'.Str::random(10), 'guard_name'=>'web']);

        return [$project, $manager, $role];
    }
}
