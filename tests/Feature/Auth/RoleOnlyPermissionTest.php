<?php

namespace Tests\Feature\Auth;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RoleOnlyPermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_gets_permissions_through_roles_only(): void
    {
        $permission = Permission::create(['name' => 'transactions.view', 'guard_name' => 'web']);
        $role = Role::create(['name' => 'viewer', 'guard_name' => 'web', 'display_name' => 'Viewer']);
        $role->givePermissionTo($permission);
        $user = User::factory()->create();

        $user->assignRole('viewer');

        $this->assertTrue($user->can('transactions.view'));
        $this->assertSame(['viewer'], $user->getRoleNames()->all());
        $this->assertDatabaseCount('model_has_permissions', 0);
    }
}
