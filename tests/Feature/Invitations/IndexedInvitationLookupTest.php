<?php

namespace Tests\Feature\Invitations;

use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\Projects\ProjectInvitationService;
use App\Services\Teams\TeamInvitationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class IndexedInvitationLookupTest extends TestCase
{
    use CreatesProjectInvitationFixture;
    use RefreshDatabase;

    private Project $project;

    private User $manager;

    private Role $role;

    private int $teamId;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->project, $this->manager, $this->role] = $this->createProjectInvitationFixture();
        $this->teamId = FinanceScope::create(['type' => 'team', 'name' => 'Test team', 'status' => 'active'])->id;
    }

    private function invitation(int $scope, string $token, bool $indexed): int
    {
        return DB::table('finance_scope_invitations')->insertGetId([
            'finance_scope_id' => $scope,
            'email' => Str::uuid().'@example.test',
            'status' => 'pending',
            'token_hash' => Hash::make($token),
            'token_digest' => $indexed ? hash('sha256', $token) : null,
            'expires_at' => now()->addDay(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_indexed_project_token_does_not_scan_legacy_hashes(): void
    {
        $token = Str::random(64);
        $id = $this->invitation($this->project->finance_scope_id, $token, true);
        $hash = DB::table('finance_scope_invitations')->where('id', $id)->value('token_hash');
        $this->invitation($this->project->finance_scope_id, Str::random(64), false);
        Hash::shouldReceive('check')->once()->with($token, $hash)->andReturn(true);
        $this->assertSame($id, app(ProjectInvitationService::class)->resolve($token)->id);
    }

    public function test_unindexed_project_and_team_tokens_are_rejected_even_with_old_config_enabled(): void
    {
        config(['finmanage.invitation.legacy_token_lookup' => true]);
        foreach ([$this->project->finance_scope_id => ProjectInvitationService::class, $this->teamId => TeamInvitationService::class] as $scope => $service) {
            $token = Str::random(64);
            $this->invitation($scope, $token, false);
            try {
                app($service)->resolve($token);
                $this->fail('Unindexed invitations must not use legacy lookup.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_indexed_team_token_and_unindexed_token(): void
    {
        $token = Str::random(64);
        $id = $this->invitation($this->teamId, $token, true);
        $this->assertSame($id, app(TeamInvitationService::class)->resolve($token)->id);
        $legacy = Str::random(64);
        $this->invitation($this->teamId, $legacy, false);
        $this->expectException(AuthorizationException::class);
        app(TeamInvitationService::class)->resolve($legacy);
    }

    public function test_reissuing_project_invitation_invalidates_the_old_indexed_token(): void
    {
        Mail::fake();
        [$project, $actor, $role] = [$this->project, $this->manager, $this->role];
        $email = Str::uuid().'@example.test';
        $service = app(ProjectInvitationService::class);
        $old = $service->invite($project, $email, $role, $actor);
        $oldToken = $old->plainToken;
        $new = $service->invite($project, $email, $role, $actor);
        $this->assertSame($old->id, $new->id);
        $this->assertSame(hash('sha256', $new->plainToken), $new->token_digest);
        $this->assertSame($new->id, $service->resolve($new->plainToken)->id);
        $this->expectException(AuthorizationException::class);
        $service->resolve($oldToken);
    }

    public function test_new_invitee_can_accept_without_removing_existing_role_rows(): void
    {
        Mail::fake();
        [$project, $actor, $role] = [$this->project, $this->manager, $this->role];
        $invitee = User::factory()->create(['status' => 'active']);
        $service = app(ProjectInvitationService::class);
        $invitation = $service->invite($project, $invitee->email, $role, $actor);
        $deletions = [];
        DB::listen(function ($event) use (&$deletions): void {
            if (preg_match('/^\s*delete\b/i', $event->sql)) {
                $deletions[] = $event->sql;
            }
        });
        $service->accept($invitation->plainToken, $invitee);
        $this->assertSame([], $deletions);
        $this->assertSame(1, DB::table('finance_scope_members')->where('finance_scope_id', $this->project->finance_scope_id)->where('user_id', $invitee->id)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('model_has_roles')->where('finance_scope_id', $this->project->finance_scope_id)->where('model_id', $invitee->id)->count());
        $this->assertSame('accepted', $invitation->fresh()->status);
    }

    public function test_wrong_user_cannot_accept_project_or_team_invitation(): void
    {
        $wrong = User::factory()->create(['status' => 'active']);
        foreach ([$this->project->finance_scope_id => ProjectInvitationService::class, $this->teamId => TeamInvitationService::class] as $scope => $service) {
            $token = Str::random(64);
            $id = $this->invitation($scope, $token, true);
            try {
                app($service)->accept($token, $wrong);
                $this->fail('Wrong user accepted');
            } catch (AuthorizationException) {
                $this->assertSame('pending', DB::table('finance_scope_invitations')->where('id', $id)->value('status'));
                $this->assertSame(0, DB::table('finance_scope_members')->where('finance_scope_id', $scope)->where('user_id', $wrong->id)->count());
            }
        }
    }

    public function test_decline_never_creates_membership(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $token = Str::random(64);
        $id = DB::table('finance_scope_invitations')->insertGetId([
            'finance_scope_id' => $this->project->finance_scope_id, 'email' => $user->email, 'status' => 'pending',
            'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token),
            'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(ProjectInvitationService::class)->decline($token, $user);
        $this->assertSame('declined', DB::table('finance_scope_invitations')->where('id', $id)->value('status'));
        $this->assertSame(0, DB::table('finance_scope_members')->where('finance_scope_id', $this->project->finance_scope_id)->where('user_id',$user->id)->count());
    }
}
