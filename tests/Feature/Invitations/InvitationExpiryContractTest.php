<?php

namespace Tests\Feature\Invitations;

use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\User;
use App\Services\Projects\ProjectInvitationService;
use App\Services\Teams\TeamInvitationService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InvitationExpiryContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_project_invitation_defers_status_write_while_project_or_parent_is_changing(): void
    {
        foreach (['project', 'parent'] as $changing) {
            $owner = User::factory()->create();
            $project = \Tests\Support\ProjectFixture::create([
                'created_by_user_id' => $owner->id, 'name' => 'Expiry '.$changing, 'code' => 'EXPIRY-FENCE-'.$changing,
            ])->refresh();
            $scope = $project->financeScope;
            $parent = FinanceScope::findOrFail($scope->parent_scope_id);
            $token = 'expiry-fence-'.$changing;
            $invitation = FinanceScopeInvitation::create([
                'finance_scope_id' => $scope->id, 'email' => $changing.'@example.test', 'status' => 'pending',
                'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'expires_at' => now()->subMinute(),
            ]);
            $target = $changing === 'project' ? $scope : $parent;
            $run = DB::table('migration_runs')->insertGetId(['run_key' => 'expiry-'.$changing, 'run_type' => 'timezone',
                'status' => 'applying', 'rule_version' => '1', 'scope_id' => $target->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('finance_scopes')->where('id', $target->id)->update(['active_change_id' => $run]);
            $revisions = [$parent->fresh()->data_revision, $scope->fresh()->data_revision];

            try {
                app(ProjectInvitationService::class)->resolve($token);
                $this->fail('An expired invitation must not be accepted.');
            } catch (AuthorizationException) {
                $this->assertSame('pending', $invitation->fresh()->status);
                $this->assertSame($revisions, [$parent->fresh()->data_revision, $scope->fresh()->data_revision]);
            }

            DB::table('finance_scopes')->where('id', $target->id)->update(['active_change_id' => null]);
            try {
                app(ProjectInvitationService::class)->resolve($token);
                $this->fail('An expired invitation must not become valid after the fence is released.');
            } catch (AuthorizationException) {
                $this->assertSame('expired', $invitation->fresh()->status);
                $this->assertSame([(int) $revisions[0] + 1, (int) $revisions[1] + 1],
                    [(int) $parent->fresh()->data_revision, (int) $scope->fresh()->data_revision]);
            }
        }
    }

    public function test_project_invitation_registration_is_blocked_by_project_or_parent_fence(): void
    {
        foreach (['project', 'parent'] as $changing) {
            $owner = User::factory()->create();
            $project = \Tests\Support\ProjectFixture::create([
                'created_by_user_id' => $owner->id, 'name' => 'Register '.$changing, 'code' => 'REGISTER-FENCE-'.$changing,
            ])->refresh();
            $scope = $project->financeScope;
            $targetId = $changing === 'project' ? $scope->id : $scope->parent_scope_id;
            $token = 'register-fence-'.$changing;
            $email = 'register-fence-'.$changing.'@example.test';
            FinanceScopeInvitation::create([
                'finance_scope_id' => $scope->id, 'email' => $email, 'status' => 'pending',
                'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'expires_at' => now()->addDay(),
            ]);
            $run = DB::table('migration_runs')->insertGetId(['run_key' => 'register-'.$changing, 'run_type' => 'timezone',
                'status' => 'applying', 'rule_version' => '1', 'scope_id' => $targetId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('finance_scopes')->where('id', $targetId)->update(['active_change_id' => $run]);

            $this->postJson('/project-invitations/'.$token.'/register', [
                'name' => 'New Guest', 'password' => 'password', 'password_confirmation' => 'password',
            ])->assertStatus(409);
            $this->assertDatabaseMissing('users', ['email' => $email]);
            $this->assertDatabaseHas('finance_scope_invitations', ['email' => $email, 'status' => 'pending']);
            DB::table('finance_scopes')->where('id', $targetId)->update(['active_change_id' => null]);
        }
    }

    public function test_team_invitation_decline_and_expiry_respect_the_scope_fence(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team invitation fence']);
        $invitee = User::factory()->create(['status' => 'active', 'email_verified_at' => now()]);
        $service = app(TeamInvitationService::class);
        $invitation = $service->invite($team, $invitee->email, $owner);
        $token = $invitation->plainToken;
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'team-invitation-fence', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
        $revision = (int) $team->fresh()->data_revision;

        try {
            $service->decline($token, $invitee);
            $this->fail('Declining must not write during a scope change.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertSame($revision, (int) $team->fresh()->data_revision);

        $invitation->update(['expires_at' => now()->subMinute()]);
        try {
            $service->resolve($token);
            $this->fail('An expired invitation must be rejected.');
        } catch (AuthorizationException) {
            $this->assertSame('pending', $invitation->fresh()->status);
            $this->assertSame($revision, (int) $team->fresh()->data_revision);
        }
        DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => null]);
        try {
            $service->resolve($token);
            $this->fail('The invitation is still expired.');
        } catch (AuthorizationException) {
            $this->assertSame('expired', $invitation->fresh()->status);
            $this->assertSame($revision + 1, (int) $team->fresh()->data_revision);
        }
    }

    public function test_team_invitation_management_and_acceptance_are_blocked_by_the_scope_fence(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team management fence']);
        $invitee = User::factory()->create(['status' => 'active', 'email_verified_at' => now()]);
        $service = app(TeamInvitationService::class);
        $invitation = $service->invite($team, $invitee->email, $owner);
        $token = $invitation->plainToken;
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'team-invitation-management-fence', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
        $revision = (int) $team->fresh()->data_revision;

        foreach ([
            fn () => $service->invite($team, 'second-invitation@example.test', $owner),
            fn () => $service->resend($invitation, $owner),
            fn () => $service->revoke($invitation, $owner),
            fn () => $service->accept($token, $invitee),
        ] as $write) {
            try {
                $write();
                $this->fail('Invitation write must wait for the scope change.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertSame($revision, (int) $team->fresh()->data_revision);
        $this->assertDatabaseMissing('finance_scope_invitations', ['email' => 'second-invitation@example.test']);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id]);
    }

    public function test_project_and_team_invitations_expire_at_the_exact_deadline(): void
    {
        $this->travelTo(now()->startOfSecond());
        $owner = User::factory()->create();
        foreach (['project' => ProjectInvitationService::class, 'team' => TeamInvitationService::class] as $type => $service) {
            $scope = $type === 'project'
                ? \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Expiry project', 'code' => 'EXPIRY-PROJECT'])->financeScope
                : FinanceScope::create(['type' => $type, 'owner_user_id' => $owner->id, 'name' => ucfirst($type), 'status' => 'active']);
            $deadline = now()->addHour();
            $token = 'w02-'.$type.'-deadline';
            $invite = FinanceScopeInvitation::create([
                'finance_scope_id' => $scope->id, 'email' => $type.'@example.test', 'status' => 'pending',
                'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'expires_at' => $deadline,
            ]);

            $this->travelTo($deadline->copy()->subSecond());
            $this->assertSame($invite->id, app($service)->resolve($token)->id);
            $this->travelTo($deadline);
            try {
                app($service)->resolve($token);
                $this->fail('Invitation was accepted at its expiry time.');
            } catch (AuthorizationException) {
                $this->assertSame('expired', $invite->fresh()->status);
            }
        }
    }

    public function test_both_invitation_types_use_configured_ttl_at_issue_time(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team TTL']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project TTL', 'code' => 'TTL-PROJECT'])->refresh();
        $manager = User::factory()->create();
        $managerRole = Role::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'ttl-manager', 'guard_name' => 'web']);
        $managerRole->givePermissionTo('projects.members.manage');
        FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $manager->id, 'status' => 'active']);
        $manager->roles()->attach($managerRole->id, ['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id]);
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'ttl-viewer', 'guard_name' => 'web']);

        config(['finmanage.invitation.ttl_hours' => 12]);
        $teamInvitation = app(TeamInvitationService::class)->invite($team, 'team-ttl@example.test', $owner);
        $projectInvitation = app(ProjectInvitationService::class)->invite($project, 'project-ttl@example.test', $role, $manager);
        $this->assertTrue($teamInvitation->expires_at->equalTo(now()->addHours(12)));
        $this->assertTrue($projectInvitation->expires_at->equalTo(now()->addHours(12)));

        config(['finmanage.invitation.ttl_hours' => 36]);
        $next = app(TeamInvitationService::class)->invite($team, 'team-new-ttl@example.test', $owner);
        $this->assertTrue($next->expires_at->equalTo(now()->addHours(36)));
        $this->assertTrue($teamInvitation->fresh()->expires_at->equalTo(now()->addHours(12)));
        $this->assertTrue($projectInvitation->fresh()->expires_at->equalTo(now()->addHours(12)));
    }

    public function test_invalid_ttl_is_rejected_before_creating_invitation_or_sending_mail(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team invalid TTL']);
        config(['finmanage.invitation.ttl_hours' => '1.5']);
        $rolesBefore = DB::table('roles')->where('finance_scope_id', $team->id)->count();

        try {
            app(TeamInvitationService::class)->invite($team, 'invalid-ttl@example.test', $owner);
            $this->fail('Invalid TTL was accepted.');
        } catch (\InvalidArgumentException) {
            $this->assertDatabaseMissing('finance_scope_invitations', ['email' => 'invalid-ttl@example.test']);
            $this->assertSame($rolesBefore, DB::table('roles')->where('finance_scope_id', $team->id)->count());
            Mail::assertNothingSent();
        }
    }

    public function test_accepting_project_invitation_creates_scoped_membership_and_role_once(): void
    {
        $owner = User::factory()->create();
        $invitee = User::factory()->create(['email' => 'w02-guest@example.test']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'W02 Project', 'code' => 'W02-PROJECT'])->refresh();
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'w02-viewer', 'guard_name' => 'web']);
        $token = 'w02-project-membership-token';
        FinanceScopeInvitation::create([
            'finance_scope_id' => $project->finance_scope_id, 'email' => $invitee->email, 'status' => 'pending',
            'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'role_id' => $role->id, 'expires_at' => now()->addDay(),
        ]);

        $this->actingAs($invitee)->post('/project-invitations/'.$token.'/accept')->assertRedirect('/projects/'.$project->code);
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $project->finance_scope_id, 'user_id' => $invitee->id, 'status' => 'active']);
        $this->assertDatabaseHas('model_has_roles', ['finance_scope_id' => $project->finance_scope_id, 'model_id' => $invitee->id, 'role_id' => $role->id]);
        $this->actingAs($invitee)->post('/project-invitations/'.$token.'/accept')->assertRedirect('/projects/'.$project->code);
        $this->assertSame(1, DB::table('finance_scope_members')->where('finance_scope_id', $project->finance_scope_id)->where('user_id', $invitee->id)->count());
    }

    public function test_project_accept_rechecks_invitation_after_a_concurrent_revocation(): void
    {
        $owner = User::factory()->create();
        $invitee = User::factory()->create(['email' => 'w02-race@example.test']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Race Project', 'code' => 'W02-RACE'])->refresh();
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'w02-race-viewer', 'guard_name' => 'web']);
        $token = 'w02-revocation-race-token';
        $invite = FinanceScopeInvitation::create([
            'finance_scope_id' => $project->finance_scope_id, 'email' => $invitee->email, 'status' => 'pending',
            'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'role_id' => $role->id, 'expires_at' => now()->addDay(),
        ]);
        $revoked = false;
        DB::listen(function ($event) use (&$revoked, $invite): void {
            if (! $revoked && str_contains(strtolower($event->sql), 'select * from "finance_scope_invitations"')) {
                $revoked = true;
                DB::table('finance_scope_invitations')->where('id', $invite->id)->update(['status' => 'revoked', 'revoked_at' => now()]);
            }
        });

        try {
            app(ProjectInvitationService::class)->accept($token, $invitee);
            $this->fail('Revoked invitation was accepted.');
        } catch (AuthorizationException) {
            $this->assertTrue($revoked);
            $this->assertSame('revoked', $invite->fresh()->status);
            $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $project->finance_scope_id, 'user_id' => $invitee->id]);
        }
    }

    public function test_team_accept_rechecks_invitation_after_a_concurrent_revocation(): void
    {
        $owner = User::factory()->create();
        $invitee = User::factory()->create(['email' => 'w02-team-race@example.test']);
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id, 'name' => 'Race Team', 'status' => 'active']);
        $token = 'w02-team-revocation-race-token';
        $invite = FinanceScopeInvitation::create([
            'finance_scope_id' => $team->id, 'email' => $invitee->email, 'status' => 'pending',
            'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'role_key' => 'team-member', 'expires_at' => now()->addDay(),
        ]);
        $revoked = false;
        DB::listen(function ($event) use (&$revoked, $invite): void {
            if (! $revoked && str_contains(strtolower($event->sql), 'select * from "finance_scope_invitations"')) {
                $revoked = true;
                DB::table('finance_scope_invitations')->where('id', $invite->id)->update(['status' => 'revoked', 'revoked_at' => now()]);
            }
        });

        try {
            app(TeamInvitationService::class)->accept($token, $invitee);
            $this->fail('Revoked invitation was accepted.');
        } catch (AuthorizationException) {
            $this->assertTrue($revoked);
            $this->assertSame('revoked', $invite->fresh()->status);
            $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id]);
        }
    }

    public function test_team_revoke_rechecks_previously_loaded_invitation_status(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'W02 Team Revoke']);
        $service = app(TeamInvitationService::class);
        $invite = $service->invite($team, 'w02-revoke-race@example.test', $owner);
        DB::table('finance_scope_invitations')->where('id', $invite->id)->update(['status' => 'accepted', 'accepted_at' => now()]);

        try {
            $service->revoke($invite, $owner);
            $this->fail('An accepted invitation was revoked using stale state.');
        } catch (ValidationException) {
            $this->assertSame('accepted', $invite->fresh()->status);
        }
    }

    public function test_team_reissue_does_not_reopen_an_invitation_accepted_during_reissue(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'W02 Team Reissue']);
        $service = app(TeamInvitationService::class);
        $invite = $service->invite($team, 'w02-reissue-race@example.test', $owner);
        $changed = false;
        DB::listen(function ($event) use (&$changed, $invite): void {
            if (! $changed && str_contains(strtolower($event->sql), 'select * from "finance_scope_invitations"')) {
                $changed = true;
                DB::table('finance_scope_invitations')->where('id', $invite->id)->update(['status' => 'accepted', 'accepted_at' => now()]);
            }
        });

        try {
            $service->invite($team, 'w02-reissue-race@example.test', $owner);
            $this->fail('A reissue reopened an accepted invitation.');
        } catch (ValidationException) {
            $this->assertTrue($changed);
            // This injected write shares the connection and rolls back with the failed reissue.
            $this->assertSame('pending', $invite->fresh()->status);
            Mail::assertSentCount(1);
        }
    }

    public function test_registering_from_project_invite_requires_a_separate_acceptance(): void
    {
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Registration Project', 'code' => 'W02-REG'])->refresh();
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'registration-viewer', 'display_name' => 'Viewer', 'guard_name' => 'web']);
        $token = 'w02-registration-project-token';
        $invite = FinanceScopeInvitation::create([
            'finance_scope_id' => $project->finance_scope_id, 'email' => 'w02-registration@example.test', 'status' => 'pending',
            'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'role_id' => $role->id, 'expires_at' => now()->addDay(),
        ]);
        $this->post('/project-invitations/'.$token.'/register', [
            'name' => 'New Guest', 'password' => 'password', 'password_confirmation' => 'password',
        ])->assertRedirect('/project-invitations/'.$token);
        $user = User::query()->where('email', $invite->email)->firstOrFail();
        $this->assertSame('pending', $invite->fresh()->status);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id]);
        $this->get('/project-invitations/'.$token)->assertOk()->assertInertia(fn ($page) => $page
            ->where('invitation.can_respond', true)
            ->where('invitation.role', 'Viewer'));
        $this->post('/project-invitations/'.$token.'/accept')->assertRedirect('/projects/'.$project->code);
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
    }

    public function test_registered_invitee_returns_to_team_invitation_after_login(): void
    {
        $owner = User::factory()->create();
        $invitee = User::factory()->create(['email' => 'w02-login@example.test', 'password' => Hash::make('password')]);
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id, 'name' => 'Login Team', 'status' => 'active']);
        $token = 'w02-login-intended-token';
        FinanceScopeInvitation::create([
            'finance_scope_id' => $team->id, 'email' => $invitee->email, 'status' => 'pending',
            'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'role_key' => 'team-member', 'expires_at' => now()->addDay(),
        ]);

        $this->get('/team-invitations/'.$token)->assertOk();
        $this->post('/login', ['email' => $invitee->email, 'password' => 'password'])
            ->assertRedirect('/team-invitations/'.$token);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id]);
    }

    public function test_expired_old_token_does_not_expire_a_concurrently_reissued_invitation(): void
    {
        $owner = User::factory()->create();
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id, 'name' => 'Expiry Race Team', 'status' => 'active']);
        $token = 'w02-expiry-reissue-old-token';
        $invite = FinanceScopeInvitation::create([
            'finance_scope_id' => $team->id, 'email' => 'w02-expiry-reissue@example.test', 'status' => 'pending',
            'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'role_key' => 'team-member', 'expires_at' => now()->subSecond(),
        ]);
        $changed = false;
        DB::listen(function ($event) use (&$changed, $invite): void {
            if (! $changed && str_contains(strtolower($event->sql), 'select * from "finance_scope_invitations"')) {
                $changed = true;
                DB::table('finance_scope_invitations')->where('id', $invite->id)->update(['token_hash' => Hash::make('new-token'), 'expires_at' => now()->addDay()]);
            }
        });

        try {
            app(TeamInvitationService::class)->resolve($token);
            $this->fail('Expired token was accepted.');
        } catch (AuthorizationException) {
            $this->assertTrue($changed);
            $this->assertSame('pending', $invite->fresh()->status);
            $this->assertTrue(Hash::check('new-token', $invite->fresh()->token_hash));
        }
    }

    public function test_team_invitation_mail_waits_for_outer_transaction_commit(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'W02 Mail Transaction']);

        DB::transaction(function () use ($owner, $team): void {
            app(TeamInvitationService::class)->invite($team, 'w02-mail-commit@example.test', $owner);
            Mail::assertNothingSent();
        });
        Mail::assertSentCount(1);
    }

    public function test_database_prevents_duplicate_pending_invites_ignoring_email_case(): void
    {
        $owner = User::factory()->create();
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id, 'name' => 'Unique Team', 'status' => 'active']);
        $data = ['finance_scope_id' => $team->id, 'email' => 'w02-unique@example.test', 'status' => 'pending', 'token_hash' => Hash::make('one'), 'expires_at' => now()->addDay()];
        FinanceScopeInvitation::create($data);

        try {
            FinanceScopeInvitation::create([...$data, 'email' => 'W02-UNIQUE@example.test', 'token_hash' => Hash::make('two')]);
            $this->fail('The database accepted duplicate pending invitations.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, DB::table('finance_scope_invitations')->where('finance_scope_id', $team->id)->count());
            FinanceScopeInvitation::create([...$data, 'status' => 'declined', 'token_hash' => Hash::make('historical')]);
            $this->assertSame(2, DB::table('finance_scope_invitations')->where('finance_scope_id', $team->id)->count());
        }
    }

    public function test_concurrent_team_invite_conflict_is_a_validation_error(): void
    {
        $this->seed(PermissionSeeder::class);
        Mail::fake();
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'W02 Duplicate Race']);
        $inserted = false;
        DB::listen(function ($event) use (&$inserted, $team): void {
            if (! $inserted && str_contains(strtolower($event->sql), 'select * from "finance_scope_invitations"')) {
                $inserted = true;
                DB::table('finance_scope_invitations')->insert(['finance_scope_id' => $team->id, 'email' => 'w02-duplicate@example.test', 'status' => 'pending', 'token_hash' => Hash::make('first'), 'expires_at' => now()->addDay()]);
            }
        });

        try {
            app(TeamInvitationService::class)->invite($team, 'w02-duplicate@example.test', $owner);
            $this->fail('Concurrent duplicate was accepted.');
        } catch (ValidationException) {
            $this->assertTrue($inserted);
            // The injected insert shares the connection and rolls back with the failed attempt.
            $this->assertSame(0, DB::table('finance_scope_invitations')->where('finance_scope_id', $team->id)->count());
            Mail::assertNothingSent();
        }
    }

    public function test_invitation_preview_exposes_role_permissions_and_configured_categories(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Preview Project', 'code' => 'W02-PREVIEW'])->refresh();
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'preview-viewer', 'display_name' => 'Preview Viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('transactions.view');
        $category = Category::create(['finance_scope_id' => $project->finance_scope_id, 'name' => 'Visible category', 'type' => 'expense']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $token = 'w02-preview-permissions-token';
        FinanceScopeInvitation::create(['finance_scope_id' => $project->finance_scope_id, 'email' => 'preview@example.test', 'status' => 'pending', 'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'role_id' => $role->id, 'expires_at' => now()->addDay()]);

        $this->get('/project-invitations/'.$token)->assertOk()->assertInertia(fn ($page) => $page
            ->where('invitation.role', 'Preview Viewer')
            ->where('invitation.permission_preview.permissions.0.key', 'transactions.view')
            ->where('invitation.permission_preview.categories.0.category', 'Visible category'));
    }
}
