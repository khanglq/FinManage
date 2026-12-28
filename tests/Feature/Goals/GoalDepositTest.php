<?php

namespace Tests\Feature\Goals;

use App\Models\Goal;
use App\Models\User;
use App\Actions\Goals\DepositToGoal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class GoalDepositTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_deposit_resolves_missing_midnight_and_replays_same_choice(): void
    {
        $user = User::factory()->create();
        $scope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['business_timezone' => 'America/Sao_Paulo']);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'DST deposit', 'opening_amount' => '0', 'target_amount' => '1000', 'deposit_amount' => '0']);
        $url = '/personal/finance/goals/'.$goal->id.'/deposit';
        $payload = ['amount' => '100', 'recorded_on' => '2018-11-04', 'idempotency_key' => 'dst-deposit',
            'scope_settings_version' => 0, 'date_resolutions' => ['recorded_on' => ['time' => '01:00:00', 'offset_seconds' => -7200]]];
        $invalid = $payload;
        $invalid['date_resolutions']['recorded_on']['offset_seconds'] = -10800;
        $this->actingAs($user)->postJson($url, $invalid)->assertUnprocessable()->assertJsonValidationErrors('recorded_on');
        $this->assertDatabaseCount('goal_progress_history', 0);
        $this->assertSame('0.000', $goal->fresh()->deposit_amount);
        $this->postJson($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $history = \App\Models\GoalProgressHistory::query()->where('goal_id', $goal->id)->firstOrFail();
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $scope->id, 'entity_type' => 'goal_progress_history',
            'entity_id' => $history->id, 'field_key' => 'recorded_on', 'source_kind' => 'explicit_local',
            'origin_offset_seconds' => -7200, 'instant_utc' => '2018-11-04 03:00:00.000000']);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)
            ->update(['business_timezone' => 'America/Los_Angeles', 'settings_version' => 1]);
        $this->postJson($url, $payload)->assertRedirect();
        $this->postJson($url, $invalid)->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->assertDatabaseCount('goal_progress_history', 1);
        $this->assertSame('100.000', $goal->fresh()->deposit_amount);
    }

    public function test_personal_goal_accepts_explicit_target_date_when_midnight_is_skipped(): void
    {
        $user = User::factory()->create();
        $scope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['business_timezone' => 'America/Sao_Paulo']);
        $payload = ['name' => 'DST goal', 'opening_amount' => '0', 'target_amount' => '1000',
            'target_date' => '2018-11-04', 'scope_settings_version' => 0,
            'date_resolutions' => ['target_date' => ['time' => '01:00:00', 'offset_seconds' => -7200]]];
        $invalid = $payload;
        $invalid['date_resolutions']['target_date']['offset_seconds'] = -10800;
        $this->actingAs($user)->postJson('/personal/finance/goals', $invalid)->assertUnprocessable()->assertJsonValidationErrors('target_date');
        $this->assertDatabaseMissing('goals', ['finance_scope_id' => $scope->id, 'name' => 'DST goal']);
        $this->actingAs($user)->postJson('/personal/finance/goals', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $goal = Goal::query()->where('finance_scope_id', $scope->id)->where('name', 'DST goal')->firstOrFail();
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $scope->id, 'entity_type' => 'goal',
            'entity_id' => $goal->id, 'field_key' => 'target_date', 'source_kind' => 'explicit_local',
            'origin_offset_seconds' => -7200, 'instant_utc' => '2018-11-04 03:00:00.000000']);
        $this->putJson('/personal/finance/goals/'.$goal->id, [...$payload, 'name' => 'Unchanged date with choice'])
            ->assertUnprocessable()->assertJsonValidationErrors('date_resolution');
        $this->assertSame('DST goal', $goal->fresh()->name);
    }

    public function test_personal_deposit_replays_original_but_rejects_new_stale_form(): void
    {
        $user = User::factory()->create();
        $scope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Deposit', 'opening_amount' => '0', 'target_amount' => '1000', 'deposit_amount' => '0']);
        $payload = ['amount' => '100', 'recorded_on' => '2026-12-17', 'idempotency_key' => 'before-change', 'scope_settings_version' => 0];
        $url = '/personal/finance/goals/'.$goal->id.'/deposit';
        $this->actingAs($user)->postJson($url, $payload)->assertRedirect();
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['settings_version' => 1]);
        $this->postJson($url, $payload)->assertRedirect();
        $this->postJson($url, [...$payload, 'idempotency_key' => 'new-stale'])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->assertDatabaseCount('goal_progress_history', 1);
        $this->assertSame('100.000', $goal->fresh()->deposit_amount);
        $this->postJson($url, [...$payload, 'idempotency_key' => 'new-current', 'scope_settings_version' => 1])->assertRedirect();
        $this->assertDatabaseCount('goal_progress_history', 2);
    }

    public function test_personal_goal_form_rejects_stale_scope_settings(): void
    {
        $user = User::factory()->create();
        $scope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Before', 'opening_amount' => '0', 'target_amount' => '1000', 'deposit_amount' => '0', 'target_date' => '2026-12-17']);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['settings_version' => 1]);
        $payload = ['name' => 'After', 'opening_amount' => '0', 'target_amount' => '1000', 'target_date' => '2026-12-17'];
        $this->actingAs($user)->postJson('/personal/finance/goals', [...$payload, 'scope_settings_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->putJson('/personal/finance/goals/'.$goal->id, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->assertSame('Before', $goal->fresh()->name);
        $this->putJson('/personal/finance/goals/'.$goal->id, [...$payload, 'scope_settings_version' => 1])->assertRedirect();
        $this->assertSame('After', $goal->fresh()->name);
    }

    public function test_deposit_replay_uses_original_date_after_timezone_projection_changes(): void
    {
        $user = User::factory()->create();
        $scope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Replay timezone goal', 'opening_amount' => '0', 'target_amount' => '1000', 'deposit_amount' => '0']);
        $service = app(DepositToGoal::class);
        $original = $service->handle($goal, $user, '100', '2026-12-17', 'timezone-deposit');
        \Illuminate\Support\Facades\DB::table('goal_progress_history')->where('id', $original->id)->update(['recorded_on' => '2026-12-16']);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['business_timezone' => 'America/Los_Angeles']);
        $revision = (int) $scope->fresh()->data_revision;

        $replay = $service->handle($goal, $user, '100', '2026-12-17', 'timezone-deposit');
        $this->assertSame($original->id, $replay->id);
        $this->assertSame('2026-12-16', $replay->recorded_on->toDateString());
        $this->assertDatabaseCount('goal_progress_history', 1);
        $this->assertSame('100.000', $goal->fresh()->deposit_amount);
        $this->assertSame($revision, (int) $scope->fresh()->data_revision);
    }

    public function test_new_deposit_and_replay_obey_scope_change_fence(): void
    {
        $user = User::factory()->create();
        $scope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Fence goal', 'opening_amount' => '0', 'target_amount' => '1000', 'deposit_amount' => '0']);
        $service = app(DepositToGoal::class);
        $service->handle($goal, $user, '100', '2026-11-30', 'fence-deposit');
        $revision = (int) $scope->fresh()->data_revision;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId(['run_key' => 'goal-fence-test',
            'run_type' => 'timezone', 'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id,
            'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        foreach (['fence-deposit', 'new-deposit'] as $key) {
            try {
                $service->handle($goal, $user, '100', '2026-11-30', $key);
                $this->fail('Deposit and replay must wait for the scope change.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        $this->assertSame('100.000', $goal->fresh()->deposit_amount);
        $this->assertDatabaseCount('goal_progress_history', 1);
        $this->assertSame($revision, (int) $scope->fresh()->data_revision);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => null]);
        $service->handle($goal, $user, '100', '2026-11-30', 'fence-deposit');
        $this->assertSame($revision, (int) $scope->fresh()->data_revision);
    }

    public function test_system_admin_without_organization_membership_cannot_deposit_directly(): void
    {
        $admin = $this->authorizeAsAdmin(User::factory()->create());
        $goal = Goal::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $admin->id,
            'name' => 'Organization goal',
            'opening_amount' => '0',
            'target_amount' => '50000',
            'deposit_amount' => '0',
        ]);

        try {
            app(DepositToGoal::class)->handle($goal, $admin, '2000', '2026-11-30', 'no-org-grant');
            $this->fail('System permissions must not grant Organization goal access.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('goal_progress_history', 0);
        $this->assertSame('0.000', $goal->fresh()->deposit_amount);
    }

    public function test_goal_deposit_increases_progress(): void
    {
        $user = User::factory()->create();
        $goal = Goal::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'name' => 'Emergency Fund',
            'opening_amount' => '18000.000',
            'target_amount' => '50000.000',
            'deposit_amount' => '0.000',
        ]);
        $this->authorizeAsAdmin($user);
        $this->authorizeDefaultOrganizationForTest($user, ['goals.deposit']);

        $payload = ['amount' => '2000.000', 'recorded_on' => '2026-11-30', 'idempotency_key' => 'test-goal-progress'];
        $this->actingAs($user)->post('/organizations/default-organization/goals/'.$goal->id.'/deposit', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/organizations/default-organization/goals/'.$goal->id.'/deposit', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('goal_progress_history', 1);
        $this->post('/organizations/default-organization/goals/'.$goal->id.'/deposit', [...$payload, 'amount' => '2500'])->assertSessionHasErrors('idempotency_key');

        $goal->refresh();

        $this->assertSame('2000.000', $goal->deposit_amount);
        $this->assertSame('20000.000', $goal->progress_amount);
        $this->assertSame(40.0, $goal->progress_percent);
    }
}
