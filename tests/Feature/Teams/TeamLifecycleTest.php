<?php

namespace Tests\Feature\Teams;

use App\Models\Account;
use App\Models\User;
use App\Services\Teams\TeamLifecycleService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TeamLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['finmanage.team_lifecycle_enabled' => true]);
    }

    public function test_owner_can_archive_and_restore_team_without_losing_history(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Lifecycle team']);
        $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'name' => 'History account', 'currency' => 'VND', 'opening_balance' => '0']);
        $service = app(TeamLifecycleService::class);
        $version = $service->version($team);

        $service->change($owner, $team, 'archived', $version);
        $this->assertSame('archived', $team->fresh()->status);
        $this->assertDatabaseHas('accounts', ['id' => $account->id, 'finance_scope_id' => $team->id]);
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $team->id, 'action' => 'team.archived']);
        try {
            $service->change($owner, $team->fresh(), 'active', $version);
            $this->fail('A stale lifecycle version must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('version', $exception->errors());
        }
        $service->change($owner, $team->fresh(), 'active', $service->version($team->fresh()));
        $this->assertSame('active', $team->fresh()->status);
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $team->id, 'action' => 'team.restored']);
    }

    public function test_nonowner_and_inactive_owner_cannot_change_team_lifecycle(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $teams = app(TeamScopeService::class);
        $team = $teams->createTeam($owner, ['name' => 'Private lifecycle']);
        $teams->addAcceptedMember($team, $other, 'team-admin');
        $service = app(TeamLifecycleService::class);
        foreach ([$other, tap($owner, fn (User $user) => $user->update(['status' => 'inactive']))] as $actor) {
            try {
                $service->change($actor, $team, 'archived', $service->version($team));
                $this->fail('Only an active owner may archive.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertSame('active', $team->fresh()->status);
    }

    public function test_each_unfinished_obligation_blocks_archive_and_keeps_the_team_active(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $service = app(TeamLifecycleService::class);
        foreach (['split', 'draft', 'debt', 'payment', 'contribution'] as $kind) {
            $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Blocker '.$kind]);
            $this->createBlocker($kind, $team->id, $owner->id);
            try {
                $service->change($owner, $team, 'archived', $service->version($team));
                $this->fail("The $kind blocker must prevent archive.");
            } catch (ValidationException $exception) {
                $message = __('lang.team_lifecycle_block_'.($kind === 'draft' ? 'split' : $kind));
                $this->assertContains($message, $exception->errors()['status']);
            }
            $this->assertSame('active', $team->fresh()->status);
            $this->assertDatabaseMissing('finance_scope_access_audits', ['finance_scope_id' => $team->id, 'action' => 'team.archived']);
        }
    }

    public function test_archive_succeeds_after_all_independent_obligations_are_resolved(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Combined obligations']);
        $service = app(TeamLifecycleService::class);
        $this->createBlocker('split', $team->id, $owner->id);
        $this->createBlocker('draft', $team->id, $owner->id);
        DB::table('team_settlement_batches')->where('finance_scope_id', $team->id)->where('status', 'draft')
            ->update(['period_start' => '2026-02-01', 'period_end' => '2026-02-28']);
        $this->createBlocker('debt', $team->id, $owner->id);
        DB::table('team_settlement_batches')->where('finance_scope_id', $team->id)->where('period_start', '2026-01-01')
            ->update(['period_start' => '2026-03-01', 'period_end' => '2026-03-31']);
        $this->createBlocker('payment', $team->id, $owner->id);
        $this->createBlocker('contribution', $team->id, $owner->id);
        $this->assertSame(['split', 'payment', 'contribution', 'debt'], $service->blockers($team));

        DB::table('team_transaction_splits')->where('finance_scope_id', $team->id)->update(['status' => 'settled']);
        DB::table('team_settlement_batches')->where('finance_scope_id', $team->id)->where('status', 'draft')->update(['status' => 'closed']);
        DB::table('team_settlement_payments')->where('finance_scope_id', $team->id)->update(['status' => 'confirmed']);
        $operationIds = DB::table('team_contributions')->where('finance_scope_id', $team->id)->pluck('finance_operation_id');
        DB::table('finance_operations')->whereIn('id', $operationIds)->update(['status' => 'confirmed']);
        DB::table('team_member_settlements')->where('finance_scope_id', $team->id)->update(['amount_paid' => DB::raw('amount_due'), 'status' => 'paid']);

        $this->assertSame([], $service->blockers($team));
        $service->change($owner, $team, 'archived', $service->version($team));
        $this->assertSame('archived', $team->fresh()->status);
        $this->assertDatabaseHas('team_contributions', ['finance_scope_id' => $team->id]);
        $this->assertDatabaseHas('team_settlement_payments', ['finance_scope_id' => $team->id, 'status' => 'confirmed']);
    }

    public function test_account_deletion_is_rejected_after_team_archive(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Archived account guard']);
        $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'name' => 'Protected account', 'currency' => 'VND', 'opening_balance' => '0']);
        $team->update(['status' => 'archived']);

        $this->actingAs($owner)->deleteJson("/teams/{$team->code}/accounts/{$account->id}")->assertNotFound();
        $this->assertNotSoftDeleted('accounts', ['id' => $account->id]);
    }

    public function test_owner_can_restore_from_settings_after_archive_and_other_members_cannot_change_status(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $teams = app(TeamScopeService::class);
        $team = $teams->createTeam($owner, ['name' => 'Settings lifecycle']);
        $teams->addAcceptedMember($team, $other, 'team-admin');
        $service = app(TeamLifecycleService::class);
        $url = "/teams/{$team->code}/settings";

        $this->actingAs($other)->patchJson("/teams/{$team->code}/lifecycle", [
            'status' => 'archived', 'version' => $service->version($team),
        ])->assertForbidden();
        $this->actingAs($owner)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('lifecycle.canManage', true)->where('lifecycle.version', $service->version($team)));
        $this->patch("/teams/{$team->code}/lifecycle", ['status' => 'archived', 'version' => $service->version($team)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('team.status', 'archived')->where('lifecycle.canManage', true));
        $this->patch("/teams/{$team->code}/lifecycle", ['status' => 'active', 'version' => $service->version($team->fresh())])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $team->fresh()->status);
    }

    public function test_archived_team_financial_pages_are_read_only(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Read only team']);
        $team->update(['status' => 'archived']);

        foreach (['accounts', 'categories', 'transactions'] as $path) {
            $this->actingAs($owner)->get("/teams/{$team->code}/$path")->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('activeScope.writable', false)
                    ->where('can_create', false)->where('can_update', false)->where('can_delete', false));
        }
        $this->get("/teams/{$team->code}/contributions")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can_record', false)->where('can_confirm', false)->where('can_manage_settings', false));
        $this->get("/teams/{$team->code}/settlements")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can_manage', false)->where('can_confirm', false));
        $this->get("/teams/{$team->code}/members")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can_manage_invitations', false));
        $this->get("/teams/{$team->code}/category-permissions")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('roles.0.can_edit', false));
    }

    public function test_audit_failure_rolls_back_the_lifecycle_change(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Audit failure team']);
        $service = app(TeamLifecycleService::class);
        DB::unprepared("CREATE TRIGGER reject_team_lifecycle_audit BEFORE INSERT ON finance_scope_access_audits WHEN NEW.action = 'team.archived' BEGIN SELECT RAISE(ABORT, 'audit unavailable'); END");

        try {
            $service->change($owner, $team, 'archived', $service->version($team));
            $this->fail('An audit failure must reject the status change.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('audit unavailable', $exception->getMessage());
        }
        $this->assertSame('active', $team->fresh()->status);
        $this->assertDatabaseMissing('finance_scope_access_audits', ['finance_scope_id' => $team->id, 'action' => 'team.archived']);
    }

    public function test_paid_and_reconciled_settlement_does_not_block_archive(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Paid team']);
        $batch = DB::table('team_settlement_batches')->insertGetId(['finance_scope_id' => $team->id,
            'period_start' => '2026-01-01', 'period_end' => '2026-01-31', 'status' => 'settled']);
        DB::table('team_member_settlements')->insert(['batch_id' => $batch, 'finance_scope_id' => $team->id,
            'member_user_id' => $owner->id, 'amount_due' => '10', 'amount_paid' => '10', 'status' => 'paid']);
        $service = app(TeamLifecycleService::class);

        $this->assertSame([], $service->blockers($team));
        $service->change($owner, $team, 'archived', $service->version($team));
        $this->assertSame('archived', $team->fresh()->status);
    }

    public function test_team_lifecycle_endpoint_is_disabled_until_explicitly_enabled(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Disabled lifecycle']);
        $service = app(TeamLifecycleService::class);
        config(['finmanage.team_lifecycle_enabled' => false]);

        $this->actingAs($owner)->patchJson("/teams/{$team->code}/lifecycle", [
            'status' => 'archived', 'version' => $service->version($team),
        ])->assertNotFound();
        $this->assertSame('active', $team->fresh()->status);
    }

    public function test_owner_can_find_restore_settings_without_a_scoped_role(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Owner restore entry']);
        $team->update(['status' => 'archived']);
        app(\App\Contracts\Auth\PermissionProvider::class)->removeRoles($owner, $team);
        $settings = "/teams/{$team->code}/settings";

        $this->actingAs($owner)->get('/teams')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('teams.0.entry_url', $settings));
        $this->get($settings)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('activeScope.isOwner', true)->where('lifecycle.canManage', true));
    }

    private function createBlocker(string $kind, int $scopeId, int $userId): void
    {
        if ($kind === 'contribution') {
            $operation = DB::table('finance_operations')->insertGetId([
                'type' => 'team_contribution', 'status' => 'pending_confirmation',
                'initiated_by_user_id' => $userId, 'occurred_at' => now(),
            ]);
            DB::table('team_contributions')->insert(['finance_operation_id' => $operation, 'finance_scope_id' => $scopeId,
                'contributor_user_id' => $userId, 'entry_mode' => 'personal_submitted', 'amount' => '10', 'contributed_at' => '2026-01-01']);
            return;
        }
        if ($kind === 'split') {
            $account = Account::create(['finance_scope_id' => $scopeId, 'created_by_user_id' => $userId,
                'name' => 'Split account', 'currency' => 'VND', 'opening_balance' => '0']);
            $category = \App\Models\Category::create(['finance_scope_id' => $scopeId, 'created_by_user_id' => $userId,
                'name' => 'Split category', 'type' => 'expense']);
            $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scopeId, 'created_by_user_id' => $userId,
                'category_id' => $category->id, 'name' => 'Split leaf']);
            $transaction = \App\Models\Transaction::create(['finance_scope_id' => $scopeId, 'created_by_user_id' => $userId,
                'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
                'name' => 'Unsettled split', 'amount' => '10', 'transaction_date' => '2026-01-01']);
            DB::table('team_transaction_splits')->insert(['transaction_id' => $transaction->id, 'finance_scope_id' => $scopeId,
                'member_user_id' => $userId, 'amount' => '10', 'status' => 'pending']);
            return;
        }
        $batch = DB::table('team_settlement_batches')->insertGetId(['finance_scope_id' => $scopeId,
            'period_start' => '2026-01-01', 'period_end' => '2026-01-31', 'status' => $kind === 'draft' ? 'draft' : 'closed']);
        if ($kind === 'draft') return;
        $settlement = DB::table('team_member_settlements')->insertGetId(['batch_id' => $batch, 'finance_scope_id' => $scopeId,
            'member_user_id' => $userId, 'amount_due' => '10', 'amount_paid' => $kind === 'payment' ? '10' : '0',
            'status' => $kind === 'payment' ? 'paid' : 'open']);
        if ($kind === 'payment') {
            DB::table('team_settlement_payments')->insert(['settlement_id' => $settlement, 'finance_scope_id' => $scopeId,
                'member_user_id' => $userId, 'amount' => '10', 'status' => 'pending_confirmation', 'initiated_by_user_id' => $userId]);
        }
    }
}
