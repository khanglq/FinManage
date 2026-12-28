<?php

namespace Tests\Feature\Projects;

use App\Models\FinanceScopeInvitation;
use App\Models\Role;
use App\Models\User;
use App\Services\Projects\ProjectInvitationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\ProjectFixture;
use Tests\TestCase;

class ProjectInvitationSingleVerificationMySqlTest extends TestCase
{
    public function test_two_accepts_interleaved_on_two_connections_have_one_effect(): void
    {
        [$user, $project, $invitation, $token, $config] = $this->fixture();
        $service = app(ProjectInvitationService::class);
        config(['database.connections.p08c_accept' => $config]);
        $ran = false;
        DB::listen(function ($event) use (&$ran, $service, $token, $user): void {
            if ($ran || ! str_contains(strtolower($event->sql), 'token_digest') || ! str_contains(strtolower($event->sql), 'finance_scope_invitations')) return;
            $ran = true;
            DB::setDefaultConnection('p08c_accept');
            try { $service->accept($token, $user); } finally { DB::setDefaultConnection('mysql'); }
        });
        $this->assertSame('accepted', $service->accept($token, $user)->status);
        $this->assertTrue($ran);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame(1, DB::table('finance_scope_members')->where('finance_scope_id', $project->finance_scope_id)->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('model_has_roles')->where('finance_scope_id', $project->finance_scope_id)->where('model_id', $user->id)->count());
        $this->assertSame(1, DB::table('finance_scope_access_audits')->where('invitation_id', $invitation->id)->where('action', 'invitation.accepted')->count());
    }

    public function test_accept_rechecks_revocation_after_initial_read_on_another_connection(): void
    {
        [$user, $project, $invitation, $token, $config] = $this->fixture();
        config(['database.connections.p08c_revoke' => $config]);
        $ran = false;
        DB::listen(function ($event) use (&$ran, $invitation): void {
            if ($ran || ! str_contains(strtolower($event->sql), 'token_digest') || ! str_contains(strtolower($event->sql), 'finance_scope_invitations')) return;
            $ran = true;
            DB::connection('p08c_revoke')->table('finance_scope_invitations')->where('id', $invitation->id)->update(['status' => 'revoked', 'revoked_at' => now()]);
        });
        try {
            app(ProjectInvitationService::class)->accept($token, $user);
            $this->fail('Revoked invitation must not be accepted.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) { $this->assertTrue($ran); }
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id]);
        $this->assertSame(0, DB::table('finance_scope_access_audits')->where('invitation_id', $invitation->id)->where('action', 'invitation.accepted')->count());
    }

    public function test_accept_waits_for_parent_lock_before_verifying_email(): void
    {
        [$user, $project, $invitation, $token, $config] = $this->fixture();
        config(['database.connections.p08c_lock' => $config]);
        $other = DB::connection('p08c_lock');
        $other->beginTransaction();
        $other->table('finance_scopes')->where('id', $project->financeScope->parent_scope_id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            app(ProjectInvitationService::class)->accept($token, $user);
            $this->fail('Accept must wait for the parent lock.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
        } finally { $other->rollBack(); }
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id]);
        $this->assertSame('accepted', app(ProjectInvitationService::class)->accept($token, $user)->status);
    }

    private function fixture(): array
    {
        $config = config('database.connections.mysql');
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'finmanage_p01_test'
            || $config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306' || ! empty($config['url'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires approved local MySQL test database.');
        }
        $owner = User::factory()->create(['status' => 'active']);
        $user = User::factory()->create(['status' => 'active', 'email_verified_at' => null]);
        $code = 'p08c-'.str()->lower(str()->random(12));
        $project = ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'P08c MySQL fixture', 'code' => $code]);
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => $code.'-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('dashboard.view');
        $token = str()->random(64);
        $invitation = FinanceScopeInvitation::create(['finance_scope_id' => $project->finance_scope_id, 'email' => $user->email,
            'role_id' => $role->id, 'role_key' => $role->name, 'invited_by_user_id' => $owner->id, 'status' => 'pending',
            'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'expires_at' => now()->addDay()]);

        return [$user, $project, $invitation, $token, $config];
    }
}
