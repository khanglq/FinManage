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

    public function test_admin_filter_uses_the_same_configured_timezone_as_display(): void
    {
        config(['finmanage.business_timezone_default' => 'America/Los_Angeles']);
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $scope = FinanceScope::create(['type' => 'organization', 'name' => 'Timezone audit', 'code' => 'TIMEZONE-AUDIT', 'status' => 'active']);
        $ids = [];
        foreach (['2026-12-16 07:59:59', '2026-12-16 08:00:00', '2026-12-17 07:59:59', '2026-12-17 08:00:00'] as $date) {
            $ids[] = DB::table('finance_scope_access_audits')->insertGetId(['finance_scope_id' => $scope->id,
                'actor_user_id' => $admin->id, 'action' => 'organization.archived', 'created_at' => $date]);
        }
        $this->actingAs($admin)->get('/admin/audit-log?scope_id='.$scope->id.'&from=2026-12-16&to=2026-12-16')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('app.businessTimezone', 'America/Los_Angeles')
                ->where('events.total', 2)->where('events.data.0.id', $ids[2])->where('events.data.1.id', $ids[1]));
    }

    public function test_admin_filter_accepts_a_day_with_missing_midnight(): void
    {
        config(['finmanage.business_timezone_default' => 'America/Sao_Paulo']);
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->actingAs($admin)->get('/admin/audit-log?from=2018-11-04')->assertOk();
        $this->get('/admin/audit-log?to=2018-11-03')->assertOk();
    }

    public function test_admin_filter_selects_both_parts_of_a_repeated_calendar_day(): void
    {
        config(['finmanage.business_timezone_default' => 'America/St_Johns']);
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $scope = FinanceScope::create(['type' => 'organization', 'name' => 'Repeated audit', 'code' => 'REPEATED-AUDIT', 'status' => 'active']);
        $ids = [];
        foreach (['1988-10-30 01:30:00', '1988-10-30 01:31:00', '1988-10-30 03:30:00'] as $date) {
            $ids[] = DB::table('finance_scope_access_audits')->insertGetId(['finance_scope_id' => $scope->id,
                'actor_user_id' => $admin->id, 'action' => 'organization.archived', 'created_at' => $date]);
        }
        $this->actingAs($admin)->get('/admin/audit-log?scope_id='.$scope->id.'&from=1988-10-30&to=1988-10-30')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('events.total', 2)
                ->where('events.data.0.id', $ids[2])->where('events.data.1.id', $ids[0]));
    }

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
