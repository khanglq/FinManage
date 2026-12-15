<?php

namespace Tests;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function actingAs(Authenticatable $user, $guard = null)
    {
        $previousUser = $this->app['auth']->guard($guard)->user();
        if ($previousUser && $previousUser->getAuthIdentifier() !== $user->getAuthIdentifier()) {
            // Separate test actors use independent sessions, as they do in the browser.
            $this->flushSession();
        }

        return parent::actingAs($user, $guard);
    }

    protected function authorizeAsAdmin(User $user): User
    {
        $this->seed(PermissionSeeder::class);
        $admin = Role::where('name', 'admin')->firstOrFail();
        $user->syncRoles([$admin]);

        return $user;
    }

    /** @param list<string> $permissions */
    protected function authorizeDefaultOrganizationForTest(User $user, array $permissions): void
    {
        $this->seed(PermissionSeeder::class);
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::firstOrCreate(
            ['finance_scope_id' => $scope->id, 'user_id' => $user->id],
            ['status' => 'active'],
        );
        $name = 'test-org-'.\Illuminate\Support\Str::uuid();
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => $name,
            'slug' => $name, 'guard_name' => 'web', 'is_system' => false]);
        $role->givePermissionTo($permissions);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $scope, $role->id);
    }
}
