<?php

namespace Tests\Feature\Auth;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminUserScopeRolesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $target;
    private Role $organizationRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->target = User::factory()->create(['status' => 'active']);
        app(PermissionProvider::class)->runInSystem(fn () => $this->target->assignRole('user'));
        $scope = app(OrganizationScopeService::class)->create($this->target, ['name' => 'Admin roles fixture', 'code' => 'ADMIN-ROLES']);
        $this->organizationRole = Role::query()->where('finance_scope_id', $scope->id)->where('name', 'organization-owner')->sole();
    }

    private function assignments(User $user): array
    {
        return DB::table('model_has_roles')->where('model_id', $user->id)->where('model_type', $user->getMorphClass())
            ->orderBy('finance_scope_id')->orderBy('role_id')->get(['finance_scope_id', 'role_id'])->map(fn ($row) => (array) $row)->all();
    }

    private function profile(User $user): array
    {
        return ['name' => 'Updated name', 'email' => $user->email, 'phone' => '', 'status' => 'active'];
    }

    public function test_update_without_roles_keeps_system_and_workspace_assignments(): void
    {
        $before = $this->assignments($this->target);
        $this->actingAs($this->admin)->patch('/settings/users/'.$this->target->id, $this->profile($this->target))->assertSessionHasNoErrors();
        $this->assertSame($before, $this->assignments($this->target));
        $this->assertSame('Updated name', $this->target->fresh()->name);
    }

    public function test_workspace_role_is_neither_selectable_nor_assignable_in_system_form(): void
    {
        $this->actingAs($this->admin)->get('/settings/users')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('roles', fn ($roles) => collect($roles)->doesntContain('id', $this->organizationRole->id)));
        $before = $this->assignments($this->target);
        $this->patchJson('/settings/users/'.$this->target->id, [...$this->profile($this->target), 'roles' => [$this->organizationRole->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('roles.0');
        $this->assertSame($before, $this->assignments($this->target));
        $this->assertNotSame('Updated name', $this->target->fresh()->name);
    }

    public function test_system_role_change_preserves_org_assignment(): void
    {
        $scope = (int) $this->organizationRole->finance_scope_id;
        $userRole = Role::whereNull('finance_scope_id')->where('name', 'user')->firstOrFail();
        $this->actingAs($this->admin)->patch('/settings/users/'.$this->target->id, [...$this->profile($this->target), 'roles' => [$userRole->id]])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('model_has_roles', ['model_id' => $this->target->id, 'finance_scope_id' => $scope, 'role_id' => $this->organizationRole->id]);
    }

    public function test_last_system_role_manager_cannot_be_disabled_or_stripped_of_role(): void
    {
        $this->actingAs($this->admin)->patchJson('/settings/users/'.$this->admin->id, [...$this->profile($this->admin), 'roles' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('roles');
        $this->assertNotEmpty(app(PermissionProvider::class)->roleIdsForUserInSystem($this->admin));
        $this->patchJson('/settings/users/'.$this->admin->id, [...$this->profile($this->admin), 'status' => 'inactive'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('active', $this->admin->fresh()->status);
    }

    public function test_role_write_failure_rolls_back_profile_and_assignments(): void
    {
        if (DB::getDriverName() !== 'sqlite') $this->markTestSkipped('Trigger fixture is SQLite-specific.');
        $role = Role::create(['name' => 'p06a-auditor', 'guard_name' => 'web']);
        $before = $this->assignments($this->target);
        $oldName = $this->target->name;
        DB::unprepared("CREATE TRIGGER p06a_fail_assignment BEFORE INSERT ON model_has_roles WHEN NEW.role_id = {$role->id} BEGIN SELECT RAISE(ABORT, 'simulated assignment failure'); END");
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->admin)->patch('/settings/users/'.$this->target->id, [...$this->profile($this->target), 'roles' => [$role->id]]);
            $this->fail('The update must fail with the assignment write.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('simulated assignment failure', $exception->getMessage());
        }
        $this->assertSame($oldName, $this->target->fresh()->name);
        $this->assertSame($before, $this->assignments($this->target));
    }

    public function test_last_role_manager_cannot_be_hidden_by_user_manager(): void
    {
        $operator = User::factory()->create(['status' => 'active']);
        $operatorRole = Role::create(['name' => 'user-operator-p06', 'guard_name' => 'web']);
        $operatorRole->givePermissionTo('settings.users.manage');
        app(PermissionProvider::class)->runInSystem(fn () => $operator->assignRole($operatorRole));
        $this->actingAs($operator)->deleteJson('/settings/users/'.$this->admin->id)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertNull($this->admin->fresh()->deleted_at);
    }

    public function test_user_manager_cannot_grant_system_permissions_they_do_not_have(): void
    {
        $operator = User::factory()->create(['status' => 'active']);
        $operatorRole = Role::create(['name' => 'restricted-operator-p06', 'guard_name' => 'web']);
        $operatorRole->givePermissionTo('settings.users.manage');
        app(PermissionProvider::class)->runInSystem(fn () => $operator->assignRole($operatorRole));
        $adminRole = Role::whereNull('finance_scope_id')->where('name', 'admin')->firstOrFail();
        $before = $this->assignments($this->target);
        $this->actingAs($operator)->patchJson('/settings/users/'.$this->target->id, [...$this->profile($this->target), 'roles' => [$adminRole->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('roles');
        $this->assertSame($before, $this->assignments($this->target));
        $this->assertNotSame('Updated name', $this->target->fresh()->name);
        $this->postJson('/settings/users', ['name' => 'Forbidden new user', 'email' => 'p06a-forbidden@example.test',
            'status' => 'active', 'password' => 'password', 'roles' => [$adminRole->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('roles');
        $this->assertDatabaseMissing('users', ['email' => 'p06a-forbidden@example.test']);
    }

    public function test_user_manager_can_save_unchanged_roles_they_cannot_grant(): void
    {
        $operator = User::factory()->create(['status' => 'active']);
        $operatorRole = Role::create(['name' => 'restricted-editor-p06', 'guard_name' => 'web']);
        $operatorRole->givePermissionTo('settings.users.manage');
        app(PermissionProvider::class)->runInSystem(fn () => $operator->assignRole($operatorRole));
        $adminRole = Role::whereNull('finance_scope_id')->where('name', 'admin')->firstOrFail();
        $before = $this->assignments($this->admin);
        $this->actingAs($operator)->patch('/settings/users/'.$this->admin->id, [...$this->profile($this->admin), 'roles' => [$adminRole->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame($before, $this->assignments($this->admin));
    }

    public function test_removing_last_user_manager_permission_from_system_role_is_blocked(): void
    {
        $adminRole = Role::whereNull('finance_scope_id')->where('name', 'admin')->firstOrFail();
        $adminRole->revokePermissionTo('settings.users.manage');
        $role = Role::create(['name' => 'sole-user-manager-p06', 'guard_name' => 'web', 'display_name' => 'User Manager']);
        $role->givePermissionTo('settings.users.manage');
        app(PermissionProvider::class)->runInSystem(fn () => $this->target->assignRole($role));
        $this->actingAs($this->admin)->patchJson('/settings/roles/'.$role->id, [
            'name' => $role->name, 'display_name' => $role->display_name, 'description' => null,
            'permissions' => [], 'category_scope' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->assertTrue($role->fresh()->hasPermissionTo('settings.users.manage'));
    }
}
