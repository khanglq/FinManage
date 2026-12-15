<?php

namespace Tests\Feature\Ui;

use App\Models\FinanceScope;
use App\Models\User;
use App\Models\Role;
use App\Contracts\Auth\PermissionProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminScopeInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_filter_operational_scope_metadata_without_personal_contents(): void
    {
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $owner = User::factory()->create(['status' => 'active']);
        $personal = FinanceScope::create(['type' => 'personal', 'owner_user_id' => $owner->id, 'name' => 'Private account name',
            'code' => 'private-code', 'status' => 'active', 'metadata' => ['secret' => 'private finance details']]);
        FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id, 'name' => 'Team metadata', 'code' => 'TEAM-METADATA', 'status' => 'active']);

        $this->actingAs($admin)->get('/admin/scopes?type=personal&owner_id='.$owner->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/Scopes')->where('activeScope.kind', 'admin')
                ->where('scopes.total', 1)->where('scopes.data.0.id', $personal->id)
                ->where('scopes.data.0.name', null)->where('scopes.data.0.code', null)
                ->missing('scopes.data.0.metadata')->where('filters.type', 'personal'));
        $this->get('/admin/scopes?type=invalid')->assertSessionHasErrors('type');
    }

    public function test_regular_user_cannot_access_scope_inventory(): void
    {
        $this->actingAs(User::factory()->create(['status' => 'active']))->get('/admin/scopes')->assertForbidden();
        $viewer = User::factory()->create(['status' => 'active']);
        \Spatie\Permission\Models\Permission::findOrCreate('settings.view', 'web');
        $role = Role::create(['finance_scope_id' => 0, 'name' => 'scope-settings-viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('settings.view');
        app(PermissionProvider::class)->runInSystem(fn () => $viewer->assignRole($role));
        $this->actingAs($viewer)->get('/admin/scopes')->assertForbidden();
    }
}
