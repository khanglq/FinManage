<?php

namespace Tests\Feature\Ui;

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminConsoleWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_page_renders_admin_console_scope_and_shortcuts(): void
    {
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        User::factory()->create(['status' => 'active']);
        User::factory()->create(['status' => 'inactive']);
        Role::create(['name' => 'auditor', 'guard_name' => 'web']);
        Setting::create(['key' => 'application', 'value' => ['company' => 'Acme Finance']]);
        Setting::create(['user_id' => $admin->id, 'key' => 'profile', 'value' => ['density' => 'compact']]);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('activeScope.kind', 'admin')
                ->where('availableScopes.groups.admin.0.href', '/admin')
                ->where('summary.user_total', 3)
                ->where('summary.active_user_total', 2)
                ->where('summary.role_total', 3)
                ->where('summary.setting_total', 3)
                ->has('currencyCatalog', 2)
                ->where('shortcuts.settings', '/admin/settings')
                ->where('shortcuts.users', '/admin/users')
                ->where('shortcuts.roles', '/settings/roles'));
    }

    public function test_legacy_settings_page_still_renders_admin_scope(): void
    {
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));

        $this->actingAs($admin)
            ->get('/settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('activeScope.kind', 'admin')
                ->where('shortcuts.settings', '/settings')
                ->where('shortcuts.users', '/settings/users'));
    }
}
