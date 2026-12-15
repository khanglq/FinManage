<?php

namespace Tests\Feature\Invitations;

use App\Mail\ProjectInvitationMail;
use App\Models\Permission;
use App\Models\User;
use App\Services\Projects\ProjectInvitationService;
use App\Services\Auth\PermissionCatalog;
use App\Services\Teams\TeamInvitationService;
use App\Services\Teams\TeamScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProjectInvitationManagementTest extends TestCase
{
    use CreatesProjectInvitationFixture;
    use RefreshDatabase;

    public function test_manager_can_resend_without_reissuing_then_revoke_an_invitation(): void
    {
        Mail::fake();
        [$project, $manager, $role] = $this->createProjectInvitationFixture();
        $service = app(ProjectInvitationService::class);
        $invitation = $service->invite($project, 'invited-'.Str::random(10).'@example.test', $role, $manager);
        $token = $invitation->plainToken;
        $hash = $invitation->token_hash;
        $deadline = $invitation->expires_at->toISOString();
        $base = "/projects/{$project->code}/invitations/{$invitation->id}";

        $version = $invitation->managementVersion();
        $this->actingAs($manager)->post($base.'/resend', ['version'=>$version])->assertRedirect();
        $this->assertSame($hash, $invitation->fresh()->token_hash);
        $this->assertSame($deadline, $invitation->fresh()->expires_at->toISOString());
        Mail::assertSent(ProjectInvitationMail::class, 2);
        $this->assertSame($invitation->id, $service->resolve($token)->id);

        $this->actingAs($manager)->post($base.'/revoke', ['version'=>$version])->assertRedirect();
        $this->assertSame('revoked', $invitation->fresh()->status);
        try {
            $service->resolve($token);
            $this->fail('A revoked invitation remained valid.');
        } catch (AuthorizationException) {
            $this->assertNotNull($invitation->fresh()->revoked_at);
        }
        $this->actingAs($manager)->post($base.'/resend', ['version'=>$version])->assertStatus(422);
        $this->actingAs($manager)->post($base.'/revoke', ['version'=>$version])->assertSessionHasErrors('invitation');
        $this->assertSame('revoked', $invitation->fresh()->status);
    }

    public function test_invitation_management_is_scoped_and_requires_permission(): void
    {
        Mail::fake();
        [$project, $manager, $role] = $this->createProjectInvitationFixture();
        [$other, $otherManager] = $this->createProjectInvitationFixture();
        $invitation = app(ProjectInvitationService::class)->invite($project, 'scope-'.Str::random(10).'@example.test', $role, $manager);
        $outsider = User::factory()->create();

        $this->actingAs($otherManager)->post("/projects/{$other->code}/invitations/{$invitation->id}/revoke")->assertNotFound();
        $this->assertSame('pending', $invitation->fresh()->status);
        try {
            app(ProjectInvitationService::class)->revoke($invitation, $outsider);
            $this->fail('The service allowed an unauthorized actor.');
        } catch (AuthorizationException) {
            $this->assertSame('pending', $invitation->fresh()->status);
        }
        try {
            app(ProjectInvitationService::class)->resend($invitation, $outsider);
            $this->fail('The service allowed an unauthorized resend.');
        } catch (AuthorizationException) {
            $this->assertSame('pending', $invitation->fresh()->status);
        }
    }

    public function test_revoking_a_stale_snapshot_cannot_revoke_a_reissued_project_invitation(): void
    {
        Mail::fake();
        [$project, $manager, $role] = $this->createProjectInvitationFixture();
        $service = app(ProjectInvitationService::class);
        $invite = $service->invite($project, 'race-'.Str::random(10).'@example.test', $role, $manager);
        $stale = $invite->fresh();
        $freshToken = Str::random(64);
        $freshHash = Hash::make($freshToken);
        $invite->update(['token_hash' => $freshHash, 'token_digest' => hash('sha256', $freshToken)]);

        $base = "/projects/{$project->code}/invitations/{$invite->id}";
        $this->actingAs($manager)->post($base.'/revoke', ['version'=>$stale->managementVersion()])->assertSessionHasErrors('invitation');
        $this->assertSame('pending', $invite->fresh()->status);

        try {
            $service->revoke($stale, $manager);
            $this->fail('A stale revoke invalidated a reissued invitation.');
        } catch (ValidationException) {
            $this->assertSame('pending', $invite->fresh()->status);
            $this->assertSame($freshHash, $invite->fresh()->token_hash);
        }
    }

    public function test_revoking_a_stale_snapshot_cannot_revoke_a_reissued_team_invitation(): void
    {
        foreach (app(PermissionCatalog::class)->permissionKeys() as $key) {
            Permission::query()->firstOrCreate(['name'=>$key, 'guard_name'=>'web']);
        }
        Mail::fake();
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name'=>'Stale revoke team']);
        $service = app(TeamInvitationService::class);
        $invite = $service->invite($team, 'team-race-'.Str::random(10).'@example.test', $owner);
        $stale = $invite->fresh();
        $freshToken = Str::random(64);
        $freshHash = Hash::make($freshToken);
        $invite->update(['token_hash'=>$freshHash, 'token_digest'=>hash('sha256', $freshToken)]);

        $this->actingAs($owner)->delete("/teams/{$team->code}/invitations/{$invite->id}", ['version'=>$stale->managementVersion()])->assertSessionHasErrors('invitation');
        $this->assertSame('pending', $invite->fresh()->status);

        try {
            $service->revoke($stale, $owner);
            $this->fail('A stale revoke invalidated a reissued team invitation.');
        } catch (ValidationException) {
            $this->assertSame('pending', $invite->fresh()->status);
            $this->assertSame($freshHash, $invite->fresh()->token_hash);
        }
    }
}
