<?php

namespace Tests\Feature\Routing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppRouteSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_dashboard(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_authenticated_user_can_open_core_pages(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $user = User::where('email', 'admin@example.test')->firstOrFail();
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::firstOrCreate(['finance_scope_id' => $organization->id, 'user_id' => $user->id], ['status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $organization->id, 'name' => 'smoke-org-reader', 'guard_name' => 'web']);
        $role->givePermissionTo(['transactions.view', 'accounts.view', 'reports.transactions.view']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);

        $this->actingAs($user)->get('/dashboard')->assertRedirect('/personal/finance');
        $this->actingAs($user)->get('/organizations/default-organization/transactions')->assertOk();
        $this->actingAs($user)->get('/organizations/default-organization/accounts')->assertOk();
        $this->actingAs($user)->get('/organizations/default-organization/reports/transactions')->assertOk();
    }
}
