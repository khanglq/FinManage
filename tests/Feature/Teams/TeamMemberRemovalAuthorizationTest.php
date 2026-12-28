<?php

namespace Tests\Feature\Teams;

use App\Models\User;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamMemberRemovalAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_membership_changes_are_versioned_and_wait_for_scope_change(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $service = app(TeamScopeService::class);
        $team = $service->createTeam($owner, ['name' => 'Fenced team']);
        $before = (int) $team->fresh()->data_revision;
        $service->addAcceptedMember($team, $member);
        $this->assertGreaterThan($before, (int) $team->fresh()->data_revision);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId(['run_key' => 'team-member-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
        foreach ([fn () => $service->removeMember($team, $member, $owner), fn () => $service->addAcceptedMember($team, $other)] as $write) {
            try {
                $write();
                $this->fail('Team membership must wait while its scope is being converted.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $member->id, 'status' => 'active']);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $other->id]);
    }

    public function test_removing_team_owner_returns_localized_error_without_removing_membership(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team membership']);

        foreach (['vi' => 'Không thể xóa chủ đội nhóm.', 'en' => 'The team owner cannot be removed.'] as $locale => $message) {
            $this->actingAs($owner)->withSession(['language' => $locale])
                ->deleteJson('/teams/'.$team->code.'/members/'.$owner->id)
                ->assertStatus(422)->assertJsonPath('message', $message);
        }
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $owner->id, 'status' => 'active']);
    }

    public function test_owner_can_remove_member_and_revoke_team_role(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $service = app(TeamScopeService::class);
        $team = $service->createTeam($owner, ['name' => 'Team membership']);
        $service->addAcceptedMember($team, $member);

        $this->actingAs($owner)->delete('/teams/'.$team->code.'/members/'.$member->id)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $member->id, 'status' => 'removed']);
        $this->assertDatabaseMissing('model_has_roles', ['finance_scope_id' => $team->id, 'model_id' => $member->id]);
    }
}
