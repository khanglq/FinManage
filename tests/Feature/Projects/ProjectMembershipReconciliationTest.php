<?php

namespace Tests\Feature\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\Projects\ProjectMembershipReconciliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectMembershipReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reconciliation_inspects_but_never_creates_membership_from_a_role(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $missing = User::factory()->create(['status' => 'active']);
        $inactive = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'A', 'code' => 'MEMBERS-A']);
        $role = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'reconcile-test',
            'guard_name' => 'web',
        ]);
        $permissions = app(PermissionProvider::class);
        $permissions->assignRole($missing, $project->financeScope, $role->id);
        $permissions->assignRole($inactive, $project->financeScope, $role->id);
        FinanceScopeMember::create([
            'finance_scope_id' => $project->finance_scope_id,
            'user_id' => $inactive->id,
            'status' => 'inactive',
            'joined_at' => now()->subDay(),
            'removed_at' => now(),
        ]);

        $service = app(ProjectMembershipReconciliation::class);
        $preview = $service->inspect($project->financeScope);
        $this->assertSame([$missing->id], $preview['missing']);
        $this->assertSame([$inactive->id], $preview['inactive']);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $project->finance_scope_id, 'user_id' => $missing->id]);
        $this->artisan('finmanage:project-membership-reconcile', ['scope' => $project->finance_scope_id])
            ->assertExitCode(1);
        $this->artisan('finmanage:project-membership-reconcile', ['scope' => $project->finance_scope_id, '--apply' => true])
            ->assertExitCode(1);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $project->finance_scope_id, 'user_id' => $missing->id]);
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $project->finance_scope_id, 'user_id' => $inactive->id, 'status' => 'inactive']);
        try {
            $service->apply($project->financeScope);
            $this->fail('An assignment alone must never create an active membership.');
        } catch (\LogicException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $project->finance_scope_id, 'user_id' => $missing->id]);
    }
}
