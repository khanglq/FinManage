<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationOwnerFinanceAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_owner_receives_finance_permissions_only_in_owned_organization(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => 'Finance Org', 'code' => 'FINANCE-ORG']);
        $permissions = app(PermissionProvider::class);
        foreach (['accounts.view', 'accounts.create', 'accounts.balance.view', 'categories.view', 'categories.create',
            'budgets.view', 'goals.view', 'calendar.view', 'reports.view', 'reports.monthly.view'] as $permission) {
            $this->assertTrue($permissions->canInScope($owner, $organization, $permission), $permission);
            $this->assertFalse($permissions->canInSystem($owner, $permission), $permission);
        }
    }

    public function test_enable_owner_access_is_idempotent_and_rejects_shared_owner_roles(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'OWNER-ORG']);
        $role = Role::query()->where('finance_scope_id', $organization->id)->where('name', 'organization-owner')->firstOrFail();
        $role->revokePermissionTo(['transactions.view', 'transactions.create', 'reports.rollup.view']);
        $permissions = app(PermissionProvider::class);
        $this->assertFalse($permissions->canInScope($owner, $organization, 'transactions.create'));

        $this->artisan('finmanage:organization-owner-finance', ['scope' => $organization->id])->assertExitCode(1);
        $this->artisan('finmanage:organization-owner-finance', ['scope' => $organization->id, '--apply' => true])->assertExitCode(0);
        $this->artisan('finmanage:organization-owner-finance', ['scope' => $organization->id, '--apply' => true])->assertExitCode(0);
        $this->assertTrue($permissions->canInScope($owner, $organization, 'transactions.view'));
        $this->assertTrue($permissions->canInScope($owner, $organization, 'transactions.create'));
        $this->assertTrue($permissions->canInScope($owner, $organization, 'reports.rollup.view'));

        $other = User::factory()->create(['status' => 'active']);
        $permissions->assignRole($other, $organization, $role->id);
        $this->artisan('finmanage:organization-owner-finance', ['scope' => $organization->id, '--apply' => true])->assertExitCode(1);
    }
}
