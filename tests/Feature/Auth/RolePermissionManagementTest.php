<?php

namespace Tests\Feature\Auth;

use App\Models\Category;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\PermissionCatalog;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RolePermissionManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_role_is_stored_without_a_project_or_finance_scope(): void
    {
        $role = Role::create(['project_id' => null, 'finance_scope_id' => 0, 'name' => 'system-canonical-test',
            'slug' => 'system-canonical-test', 'guard_name' => 'web']);

        $this->assertNull($role->fresh()->project_id);
        $this->assertNull($role->fresh()->finance_scope_id);
    }

    public function test_system_role_rejects_legacy_zero_project_id(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Project role must use its explicit project finance scope.');
        Role::create(['project_id' => 0, 'name' => 'invalid-zero-project', 'guard_name' => 'web']);
    }

    public function test_permission_catalog_seeds_admin_with_all_known_permissions(): void
    {
        $this->seed(PermissionSeeder::class);

        $admin = Role::where('name', 'admin')->firstOrFail();
        $knownPermissions = app(PermissionCatalog::class)->permissionKeys();

        $this->assertNotEmpty($knownPermissions);

        foreach ($knownPermissions as $permission) {
            $this->assertTrue($admin->hasPermissionTo($permission), $permission);
        }
    }

    public function test_rbac_permission_catalog_i18n_keys_exist_in_supported_languages(): void
    {
        $keys = app(PermissionCatalog::class)->translationKeys();
        $vi = require resource_path('lang/vi/lang.php');
        $en = require resource_path('lang/en/lang.php');

        $this->assertNotEmpty($keys);

        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $vi, "Missing vi translation for {$key}");
            $this->assertArrayHasKey($key, $en, "Missing en translation for {$key}");
        }
    }

    public function test_user_without_role_manage_permission_cannot_open_roles_page(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)
            ->get('/settings/roles')
            ->assertForbidden();
    }

    public function test_system_role_rejects_category_scope_and_can_be_created_without_it(): void
    {
        $this->seed(PermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Meals',
            'depth' => 1,
            'path' => '/1/',
        ]);

        $this->actingAs($admin)
            ->post('/settings/roles', [
                'name' => 'analyst',
                'display_name' => 'Analyst',
                'description' => 'Read-only finance analyst',
                'permissions' => ['transactions.view', 'reports.view'],
                'category_scope' => [['type' => 'category', 'id' => $category->id]],
            ])
            ->assertRedirect()->assertSessionHasErrors('category_scope');
        $this->assertDatabaseMissing('roles', ['name' => 'analyst']);
        $this->post('/settings/roles', [
            'name' => 'analyst', 'display_name' => 'Analyst', 'description' => 'Read-only finance analyst',
            'permissions' => ['transactions.view', 'reports.view'], 'category_scope' => [],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $role = Role::where('name', 'analyst')->firstOrFail();

        $this->assertTrue($role->hasPermissionTo('transactions.view'));
        $this->assertTrue($role->hasPermissionTo('reports.view'));
        $this->assertDatabaseMissing('role_category_permissions', [
            'role_id' => $role->id,
            'category_id' => $category->id,
            'sub_category_id' => null,
        ]);
        $this->assertDatabaseMissing('role_category_permissions', [
            'role_id' => $role->id,
            'sub_category_id' => $subCategory->id,
        ]);

        $this->actingAs($admin)
            ->get('/settings/roles')
            ->assertInertia(fn (Assert $page) => $page
                ->where('roles', fn ($roles): bool => collect($roles)->contains('name', 'analyst')));
    }

    public function test_admin_role_cannot_be_deleted(): void
    {
        $this->seed(PermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $adminRole = Role::where('name', 'admin')->firstOrFail();

        $this->actingAs($admin)
            ->delete('/settings/roles/'.$adminRole->id)
            ->assertRedirect()
            ->assertSessionHasErrors('role');

        $this->assertDatabaseHas('roles', ['id' => $adminRole->id, 'name' => 'admin']);
    }

    public function test_global_role_routes_do_not_mutate_project_roles(): void
    {
        $this->seed(PermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $admin->id,
            'name' => 'Protected Project',
            'code' => 'PROTECTED-PROJECT',
        ]);
        $projectRole = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'protected-project-role',
            'guard_name' => 'web',
            'display_name' => 'Protected Project Role',
        ]);

        $payload = [
            'name' => 'mutated-project-role',
            'display_name' => 'Mutated Project Role',
            'description' => null,
            'permissions' => [],
            'category_scope' => [],
        ];

        $this->actingAs($admin)
            ->patch('/settings/roles/'.$projectRole->id, $payload)
            ->assertNotFound();

        $this->actingAs($admin)
            ->delete('/settings/roles/'.$projectRole->id)
            ->assertNotFound();

        $this->assertDatabaseHas('roles', [
            'id' => $projectRole->id,
            'name' => 'protected-project-role',
            'project_id' => $project->id,
        ]);
    }

    public function test_cannot_remove_last_role_manager_permission(): void
    {
        $this->seed(PermissionSeeder::class);
        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole('admin');
        $adminRole = Role::where('name', 'admin')->firstOrFail();

        $this->actingAs($admin)
            ->patch('/settings/roles/'.$adminRole->id, [
                'name' => 'admin',
                'display_name' => 'Administrator',
                'description' => 'System administrator',
                'permissions' => ['dashboard.view'],
                'category_scope' => [],
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('role');

        $this->assertTrue($adminRole->fresh()->hasPermissionTo('settings.roles.manage'));
    }

    public function test_global_context_zero_role_can_keep_role_management_available(): void
    {
        $this->seed(PermissionSeeder::class);
        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole('admin');
        $backupManager = User::factory()->create(['status' => 'active']);
        $backupRole = Role::create([
            'project_id' => null,
            'name' => 'backup-role-manager',
            'guard_name' => 'web',
            'display_name' => 'Backup Role Manager',
        ]);
        $backupRole->givePermissionTo(['settings.roles.manage', 'settings.users.manage']);
        $backupManager->assignRole($backupRole);
        $adminRole = Role::where('name', 'admin')->firstOrFail();

        $this->actingAs($admin)
            ->patch('/settings/roles/'.$adminRole->id, [
                'name' => 'admin',
                'display_name' => 'Administrator',
                'description' => 'System administrator',
                'permissions' => ['dashboard.view'],
                'category_scope' => [],
            ])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $this->assertFalse($adminRole->fresh()->hasPermissionTo('settings.roles.manage'));
    }

    public function test_user_without_transactions_view_cannot_open_transactions(): void
    {
        $this->seed(PermissionSeeder::class);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'no-transactions', 'guard_name' => 'web', 'display_name' => 'No Transactions']);
        $user = User::factory()->create();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);

        $this->actingAs($user)
            ->get('/organizations/default-organization/transactions')
            ->assertForbidden();
    }

    public function test_user_with_transactions_view_can_open_transactions(): void
    {
        $this->seed(PermissionSeeder::class);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'transaction-viewer', 'guard_name' => 'web', 'display_name' => 'Transaction Viewer']);
        $role->givePermissionTo('transactions.view');
        $user = User::factory()->create();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);

        $this->actingAs($user)
            ->get('/organizations/default-organization/transactions')
            ->assertOk();
    }

    public function test_user_without_settings_users_manage_cannot_open_user_management(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)
            ->get('/settings/users')
            ->assertForbidden();
    }

    public function test_inertia_shares_effective_roles_and_permissions(): void
    {
        $this->seed(PermissionSeeder::class);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create([
            'finance_scope_id' => $organization->id,
            'name' => 'transaction-reader',
            'guard_name' => 'web',
            'display_name' => 'Transaction Reader',
        ]);
        $role->givePermissionTo('transactions.view');
        $user = User::factory()->create();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);

        $this->actingAs($user)
            ->get('/organizations/default-organization/transactions')
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.roles', ['transaction-reader'])
                ->where('auth.permissions', ['transactions.view']));
    }

    public function test_application_setting_permission_does_not_require_admin_role_name(): void
    {
        $this->seed(PermissionSeeder::class);
        $role = Role::create([
            'name' => 'application-manager',
            'guard_name' => 'web',
            'display_name' => 'Application Manager',
        ]);
        $role->givePermissionTo('settings.application.update');
        $user = User::factory()->create();
        $user->assignRole($role);

        $this->actingAs($user)->patch('/settings/application', [
            'catalog_version' => 1,
            'company' => 'Permission Managed Company',
            'currency' => 'VND',
            'amount_decimals' => 3,
            'date_format' => 'Y-m-d',
            'language' => 'vi',
        ])->assertRedirect();

        $this->assertDatabaseHas('settings', ['key' => 'application']);
    }
}
