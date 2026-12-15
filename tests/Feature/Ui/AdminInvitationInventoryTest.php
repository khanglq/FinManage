<?php

namespace Tests\Feature\Ui;

use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\User;
use App\Models\Role;
use App\Contracts\Auth\PermissionProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminInvitationInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_administrator_can_filter_invitation_metadata_without_tokens(): void
    {
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $scope = FinanceScope::create(['type' => 'team', 'name' => 'Test team', 'code' => 'TEST-TEAM', 'status' => 'active']);
        $invitation = FinanceScopeInvitation::create(['finance_scope_id' => $scope->id, 'email' => 'invited@example.test',
            'status' => 'pending', 'token_hash' => Hash::make('private-token'), 'token_digest' => hash('sha256', 'private-token'), 'expires_at' => now()->subMinute()]);
        $this->actingAs($admin)->get('/admin/invitations?status=expired&scope_id='.$scope->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/Invitations')->where('invitations.total', 1)
                ->where('invitations.data.0.id', $invitation->id)->where('invitations.data.0.status', 'expired')
                ->where('invitations.data.0.email', 'invited@example.test')->missing('invitations.data.0.token_hash')
                ->missing('invitations.data.0.token_digest')->missing('invitations.data.0.encrypted_token'));
        $this->assertSame('pending', $invitation->fresh()->status);
    }

    public function test_user_without_user_management_permission_cannot_view_invitation_addresses(): void
    {
        $viewer = User::factory()->create(['status' => 'active']);
        \Spatie\Permission\Models\Permission::findOrCreate('settings.view', 'web');
        $role = Role::create(['finance_scope_id' => 0, 'name' => 'settings-viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('settings.view');
        app(PermissionProvider::class)->runInSystem(fn () => $viewer->assignRole($role));
        $this->actingAs($viewer)->get('/admin/invitations')->assertForbidden();
    }
}
