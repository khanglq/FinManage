<?php

namespace Tests\Feature\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Models\User;
use App\Services\Teams\TeamMemberRoleService;
use App\Services\Teams\TeamScopeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TeamMemberRoleChangeMySqlTest extends TestCase
{
    public function test_role_change_waits_for_team_lock_and_rejects_the_old_version(): void
    {
        $config = config('database.connections.mysql');
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'finmanage_p01_test'
            || $config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306' || ! empty($config['url'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $teams = app(TeamScopeService::class);
        $team = $teams->createTeam($owner, ['name' => 'P07 lock fixture']);
        $membership = $teams->addAcceptedMember($team, $member);
        $old = $teams->roleForKey($team, 'team-member');
        $new = $teams->roleForKey($team, 'team-admin');
        $otherRole = $teams->roleForKey($team, 'team-treasurer');
        $service = app(TeamMemberRoleService::class);
        $version = $service->version($team, $membership);
        config(['database.connections.p07_role_lock' => $config]);
        $other = DB::connection('p07_role_lock');
        $other->beginTransaction();
        $other->table('finance_scopes')->where('id', $team->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $service->change($owner, $team, $member, $old->id, $new->id, $version);
            $this->fail('A role change must wait for the team lock.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
        } finally {
            $other->rollBack();
        }
        $this->assertSame([$old->id], app(PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $team));
        $service->change($owner, $team, $member, $old->id, $new->id, $version);
        try {
            $service->change($owner, $team, $member, $new->id, $otherRole->id, $version);
            $this->fail('A stale version must not overwrite the first change.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('member', $exception->errors());
        }
        $this->assertSame([$new->id], app(PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $team));
        $this->assertSame(1, DB::table('finance_scope_access_audits')->where('finance_scope_id', $team->id)->where('action', 'member.role_changed')->count());

        $manager = User::factory()->create(['status' => 'active']);
        $managerMembership = $teams->addAcceptedMember($team, $manager, 'team-admin');
        $managerVersion = $service->version($team, $managerMembership);
        $targetVersion = $service->version($team, $membership->fresh());
        $service->change($owner, $team, $manager, $new->id, $old->id, $managerVersion);
        try {
            $service->change($manager->fresh(), $team, $member, $new->id, $otherRole->id, $targetVersion);
            $this->fail('A manager whose permission was revoked must not change another member.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame([$new->id], app(PermissionProvider::class)->roleIdsForUserInScope($member->fresh(), $team));
    }
}
