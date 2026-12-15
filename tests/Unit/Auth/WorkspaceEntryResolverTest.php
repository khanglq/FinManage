<?php

namespace Tests\Unit\Auth;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\User;
use App\Services\Scopes\WorkspaceEntryResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ProjectFixture;
use Tests\TestCase;

class WorkspaceEntryResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_settings_is_an_entry_for_a_member_with_only_update_permission(): void
    {
        $user = User::factory()->create();
        $project = ProjectFixture::create(['name' => 'Project', 'code' => 'PROJECT', 'created_by_user_id' => $user->id]);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
        $permissions = $this->createStub(PermissionProvider::class);
        $permissions->method('hasRoleAssignment')->willReturn(true);
        $permissions->method('canInScope')->willReturnCallback(
            fn (User $actor, FinanceScope $candidate, string $permission): bool => $permission === 'projects.update',
        );

        self::assertSame('/projects/PROJECT/settings', (new WorkspaceEntryResolver($permissions))->project($user, $project));
    }

    public function test_project_entry_requires_a_scoped_role_and_an_accessible_page(): void
    {
        $user = User::factory()->create();
        $project = ProjectFixture::create(['name' => 'Project A', 'code' => 'PROJECT A', 'created_by_user_id' => $user->id]);
        $scope = $project->financeScope;
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active']);
        $permissions = $this->createStub(PermissionProvider::class);
        $permissions->method('hasRoleAssignment')->willReturn(true);
        $permissions->method('canInScope')->willReturnCallback(
            fn (User $actor, FinanceScope $candidate, string $permission): bool => $permission === 'transactions.view',
        );

        self::assertSame('/projects/PROJECT%20A/transactions', (new WorkspaceEntryResolver($permissions))->project($user, $project));
    }

    public function test_system_grants_do_not_replace_a_project_role_assignment(): void
    {
        $user = User::factory()->create();
        $project = ProjectFixture::create(['name' => 'Project', 'code' => 'PROJECT', 'created_by_user_id' => $user->id]);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
        $permissions = $this->createMock(PermissionProvider::class);
        $permissions->method('hasRoleAssignment')->willReturn(false);
        $permissions->expects(self::never())->method('canInScope');

        self::assertNull((new WorkspaceEntryResolver($permissions))->project($user, $project));
    }
}
