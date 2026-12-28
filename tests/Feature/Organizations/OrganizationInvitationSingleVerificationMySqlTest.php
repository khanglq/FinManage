<?php

namespace Tests\Feature\Organizations;

use App\Models\User;
use App\Services\Organizations\OrganizationInvitationService;
use App\Models\Role;
use App\Models\Permission;
use App\Services\Scopes\OrganizationScopeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OrganizationInvitationSingleVerificationMySqlTest extends TestCase
{
    public function test_accept_rechecks_a_concurrent_revocation_on_another_connection(): void
    {
        [$owner, $invitee, $team, $invitation, $service, $config] = $this->fixture();
        $token = $invitation->plainToken;
        config(['database.connections.p08b_interleave_revoke' => $config]);
        $ran = false;
        DB::listen(function ($event) use (&$ran, $service, $invitation, $owner): void {
            if ($ran || ! str_contains(strtolower($event->sql), 'token_digest')
                || ! str_contains(strtolower($event->sql), 'finance_scope_invitations')) return;
            $ran = true;
            DB::setDefaultConnection('p08b_interleave_revoke');
            try {
                $service->revoke($invitation, $owner);
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        try {
            $service->accept($token, $invitee);
            $this->fail('A revoked invitation must not be accepted from a stale read.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue($ran);
        }
        $this->assertSame('revoked', $invitation->fresh()->status);
        $this->assertNull($invitee->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id]);
        $this->assertSame(0, DB::table('finance_scope_access_audits')->where('invitation_id', $invitation->id)->where('action', 'invitation.accepted')->count());
    }

    public function test_two_accepts_interleaved_on_two_connections_return_one_effect(): void
    {
        [, $invitee, $team, $invitation, $service, $config] = $this->fixture();
        $token = $invitation->plainToken;
        config(['database.connections.p08b_interleave_accept' => $config]);
        $ran = false;
        DB::listen(function ($event) use (&$ran, $service, $invitee, $token): void {
            if ($ran || ! str_contains(strtolower($event->sql), 'token_digest')
                || ! str_contains(strtolower($event->sql), 'finance_scope_invitations')) return;
            $ran = true;
            DB::setDefaultConnection('p08b_interleave_accept');
            try {
                $service->accept($token, $invitee);
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $this->assertSame('accepted', $service->accept($token, $invitee)->status);
        $this->assertTrue($ran);
        $this->assertNotNull($invitee->fresh()->email_verified_at);
        $this->assertSame(1, DB::table('finance_scope_members')->where('finance_scope_id', $team->id)->where('user_id', $invitee->id)->count());
        $this->assertSame(1, DB::table('model_has_roles')->where('finance_scope_id', $team->id)->where('model_id', $invitee->id)->count());
        $this->assertSame(1, DB::table('finance_scope_access_audits')->where('invitation_id', $invitation->id)->where('action', 'invitation.accepted')->count());
    }

    private function fixture(): array
    {
        $config = config('database.connections.mysql');
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'finmanage_p01_test'
            || $config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306' || ! empty($config['url'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        Mail::fake();
        Permission::query()->firstOrCreate(['name' => 'organizations.profile.update', 'guard_name' => 'web']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $owner = User::factory()->create(['status' => 'active']);
        $invitee = User::factory()->create(['status' => 'active', 'email_verified_at' => null]);
        $team = app(OrganizationScopeService::class)->create($owner, ['name' => 'P08 Org fixture', 'code' => 'p08b-'.str()->lower(str()->random(12))]);
        $role = Role::create(['finance_scope_id' => $team->id, 'name' => 'reader-'.$team->id, 'guard_name' => 'web']);
        $role->givePermissionTo('accounts.view');
        $service = app(OrganizationInvitationService::class);
        $invitation = $service->invite($team, $invitee->email, $role->id, $owner);
        return [$owner, $invitee, $team, $invitation, $service, $config];
    }

    public function test_accept_waits_for_invitation_lock_and_retry_does_not_duplicate_effects(): void
    {
        $config = config('database.connections.mysql');
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'finmanage_p01_test'
            || $config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306' || ! empty($config['url'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        Mail::fake();
        Permission::query()->firstOrCreate(['name' => 'organizations.profile.update', 'guard_name' => 'web']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $owner = User::factory()->create(['status' => 'active']);
        $invitee = User::factory()->create(['status' => 'active', 'email_verified_at' => null]);
        $team = app(OrganizationScopeService::class)->create($owner, ['name' => 'P08 Org fixture', 'code' => 'p08b-'.str()->lower(str()->random(12))]);
        $role = Role::create(['finance_scope_id' => $team->id, 'name' => 'reader-'.$team->id, 'guard_name' => 'web']);
        $role->givePermissionTo('accounts.view');
        $service = app(OrganizationInvitationService::class);
        $invitation = $service->invite($team, $invitee->email, $role->id, $owner);
        $token = $invitation->plainToken;
        config(['database.connections.p08b_invitation_lock' => $config]);
        $other = DB::connection('p08b_invitation_lock');
        $other->beginTransaction();
        $other->table('finance_scope_invitations')->where('id', $invitation->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $service->accept($token, $invitee);
            $this->fail('Accept must wait for the invitation lock.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
        } finally {
            $other->rollBack();
        }
        $this->assertNull($invitee->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $invitee->id]);
        $this->assertSame('accepted', $service->accept($token, $invitee)->status);
        $this->assertSame('accepted', $service->accept($token, $invitee->fresh())->status);
        $this->assertNotNull($invitee->fresh()->email_verified_at);
        $this->assertSame(1, DB::table('finance_scope_members')->where('finance_scope_id', $team->id)->where('user_id', $invitee->id)->count());
        $this->assertSame(1, DB::table('finance_scope_access_audits')->where('invitation_id', $invitation->id)->where('action', 'invitation.accepted')->count());
    }
}
