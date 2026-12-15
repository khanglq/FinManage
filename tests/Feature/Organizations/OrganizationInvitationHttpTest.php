<?php

namespace Tests\Feature\Organizations;

use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\OrganizationInvitationService;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationInvitationHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_invitee_sees_and_accepts_organization_invitation(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $invitee = User::factory()->create(['email' => 'invited@example.test', 'status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Example Org', 'code' => 'http-invitation-org']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'reviewer', 'guard_name' => 'web']);
        $role->givePermissionTo('accounts.view');
        $invitation = app(OrganizationInvitationService::class)->invite($scope, $invitee->email, $role->id, $owner);
        $path = '/organization-invitations/'.$invitation->plainToken;

        $this->actingAs($invitee)->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Organizations/Invitations/Accept')->where('invitation.organization.name', 'Example Org')->where('invitation.can_respond', true));
        $this->post($path.'/accept')->assertRedirect('/organizations/'.$scope->code.'/accounts');
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $invitee->id, 'status' => 'active']);
    }

    public function test_other_user_cannot_accept_the_invitation(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['email' => 'other@example.test', 'status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'http-other-org']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'reader', 'guard_name' => 'web']);
        $invitation = app(OrganizationInvitationService::class)->invite($scope, 'invited@example.test', $role->id, $owner);
        $this->actingAs($other)->post('/organization-invitations/'.$invitation->plainToken.'/accept')->assertForbidden();
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $other->id]);
    }

    public function test_invited_new_user_can_register_then_accept(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'http-register-org']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'reader', 'guard_name' => 'web']);
        $role->givePermissionTo('accounts.view');
        $invitation = app(OrganizationInvitationService::class)->invite($scope, 'new@example.test', $role->id, $owner);
        $path = '/organization-invitations/'.$invitation->plainToken;
        $this->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page->where('invitation.requires_registration', true));
        $this->post($path.'/register', ['name' => 'New user', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertRedirect($path);
        $user = User::query()->where('email', 'new@example.test')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->post($path.'/accept')->assertRedirect('/organizations/'.$scope->code.'/accounts');
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active']);
    }
}
