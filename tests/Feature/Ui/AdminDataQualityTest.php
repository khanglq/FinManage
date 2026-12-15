<?php

namespace Tests\Feature\Ui;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminDataQualityTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_admin_can_see_aggregate_project_scope_integrity_checks(): void
    {
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $organization = FinanceScope::create(['type' => 'organization', 'name' => 'Organization', 'status' => 'active']);
        $orphan = FinanceScope::create(['type' => 'project', 'parent_scope_id' => $organization->id, 'name' => 'Missing project', 'status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $admin->id, 'name' => 'Valid project', 'code' => 'QUALITY-PROJECT', 'status' => 'active']);
        $project->financeScope->update(['status' => 'paused']);
        $this->actingAs($admin)->get('/admin/data-quality')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/DataQuality')
                ->where('checks.active_scopes_without_project', 1)
                ->where('checks.active_projects_with_invalid_scope', 0)
                ->where('checks.project_status_mismatches', 1)
                ->where('examples.scopes_without_project.0.id', $orphan->id)
                ->where('examples.status_mismatches.0.project_id', $project->id));
    }

    public function test_settings_view_alone_cannot_access_integrity_checks(): void
    {
        $viewer = User::factory()->create(['status' => 'active']);
        \Spatie\Permission\Models\Permission::findOrCreate('settings.view', 'web');
        $role = Role::create(['finance_scope_id' => 0, 'name' => 'quality-settings-viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('settings.view');
        app(PermissionProvider::class)->runInSystem(fn () => $viewer->assignRole($role));
        $this->actingAs($viewer)->get('/admin/data-quality')->assertForbidden();
    }
}
