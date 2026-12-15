<?php

namespace Tests\Feature\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\User;
use App\Services\Teams\TeamInvitationService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TeamInvitationAccessGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_inactive_team_cannot_accept_an_existing_invitation(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $guest = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Inactive team invitation']);
        $service = app(TeamInvitationService::class);
        $invitation = $service->invite($team, $guest->email, $owner);
        $token = $invitation->plainToken;
        $team->update(['status' => 'inactive']);

        try {
            $service->accept($token, $guest);
            $this->fail('Inactive team accepted an invitation.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $guest->id]);
    }

    public function test_inviter_cannot_assign_role_above_own_permissions(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $inviter = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Limited inviter']);
        FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $inviter->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $team->id, 'name' => 'limited-inviter', 'guard_name' => 'web']);
        $role->givePermissionTo(['teams.view', 'teams.invitations.manage']);
        app(PermissionProvider::class)->assignRole($inviter, $team, $role->id);

        try {
            app(TeamInvitationService::class)->invite($team, 'restricted@example.invalid', $inviter, 'team-admin');
            $this->fail('Inviter granted a stronger role.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('role_key', $exception->errors());
        }
        $this->assertDatabaseMissing('finance_scope_invitations', ['finance_scope_id' => $team->id, 'email' => 'restricted@example.invalid']);
        Mail::assertNothingOutgoing();
    }

    public function test_owner_cannot_be_granted_as_an_invitation_role(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Owner invitation']);

        try {
            app(TeamInvitationService::class)->invite($team, 'owner@example.invalid', $owner, 'team-owner');
            $this->fail('An owner role was granted by invitation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('role_key', $exception->errors());
        }
        $this->assertDatabaseMissing('finance_scope_invitations', ['finance_scope_id' => $team->id, 'email' => 'owner@example.invalid']);
        Mail::assertNothingOutgoing();
    }

    public function test_inviter_cannot_assign_role_with_hidden_category(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $inviter = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Limited category']);
        $target = Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-admin')->firstOrFail();
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'Hidden', 'type' => 'expense', 'is_active' => true]);
        RoleCategoryPermission::create(['role_id' => $target->id, 'category_id' => $category->id]);
        FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $inviter->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $team->id, 'name' => 'inviter-with-actions', 'guard_name' => 'web']);
        $role->givePermissionTo($target->permissions->pluck('name')->all());
        app(PermissionProvider::class)->assignRole($inviter, $team, $role->id);

        try {
            app(TeamInvitationService::class)->invite($team, 'hidden@example.invalid', $inviter, 'team-admin');
            $this->fail('Inviter granted a hidden category.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('role_key', $exception->errors());
        }
        $this->assertDatabaseMissing('finance_scope_invitations', ['finance_scope_id' => $team->id, 'email' => 'hidden@example.invalid']);
        Mail::assertNothingOutgoing();
    }

    public function test_removed_inviter_cannot_resend_or_revoke(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Removed inviter']);
        $service = app(TeamInvitationService::class);
        $invitation = $service->invite($team, 'member@example.invalid', $owner);
        FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $owner->id)->update(['status' => 'removed']);

        foreach (['resend', 'revoke'] as $action) {
            try {
                $service->{$action}($invitation, $owner);
                $this->fail('Removed inviter managed an invitation.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertSame('pending', $invitation->fresh()->status);
    }

    public function test_accept_does_not_replace_a_member_who_joined_after_invitation(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create(['status' => 'active']);
        $guest = User::factory()->create(['status' => 'active']);
        $teams = app(TeamScopeService::class);
        $team = $teams->createTeam($owner, ['name' => 'Already joined']);
        $service = app(TeamInvitationService::class);
        $invitation = $service->invite($team, $guest->email, $owner);
        $token = $invitation->plainToken;
        $teams->addAcceptedMember($team, $guest, 'team-treasurer');
        $role = Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-treasurer')->firstOrFail();

        try {
            $service->accept($token, $guest);
            $this->fail('Existing membership must not be replaced.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invitation', $exception->errors());
        }
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseHas('model_has_roles', ['finance_scope_id' => $team->id, 'model_id' => $guest->id, 'role_id' => $role->id]);
    }
}
