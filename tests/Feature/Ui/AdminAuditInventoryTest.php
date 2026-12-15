<?php

namespace Tests\Feature\Ui;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminAuditInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_admin_can_filter_access_audit_metadata_without_private_details(): void
    {
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $scope = FinanceScope::create(['type' => 'organization', 'name' => 'Test org', 'code' => 'TEST-ORG', 'status' => 'active']);
        $id = DB::table('finance_scope_access_audits')->insertGetId(['finance_scope_id' => $scope->id, 'actor_user_id' => $admin->id,
            'action' => 'organization.archived', 'details' => json_encode(['private' => 'private details']), 'created_at' => now()]);
        $this->actingAs($admin)->get('/admin/audit-log?scope_id='.$scope->id.'&actor_id='.$admin->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/AuditLog')->where('events.total', 1)
                ->where('events.data.0.id', $id)->where('events.data.0.action', 'organization.archived')
                ->missing('events.data.0.details'));
        $this->get('/admin/audit-log?to='.now()->toDateString())->assertOk();
        $this->get('/admin/audit-log?from=2026-12-08&to=2026-12-07')->assertSessionHasErrors('to');
    }

    public function test_settings_view_alone_does_not_grant_audit_access(): void
    {
        $viewer = User::factory()->create(['status' => 'active']);
        \Spatie\Permission\Models\Permission::findOrCreate('settings.view', 'web');
        $role = Role::create(['finance_scope_id' => 0, 'name' => 'audit-settings-viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('settings.view');
        app(PermissionProvider::class)->runInSystem(fn () => $viewer->assignRole($role));
        $this->actingAs($viewer)->get('/admin/audit-log')->assertForbidden();
    }
}
