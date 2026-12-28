<?php

namespace Tests\Feature\Projects;

use App\Models\Account;
use App\Models\Goal;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectGoalTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_goal_dates_resolve_missing_midnight_with_goal_permissions(): void
    {
        $fixture = $this->projectGoalFixture(['goals.view', 'goals.create', 'goals.deposit']);
        $project = $fixture['project'];
        $project->financeScope->update(['business_timezone' => 'America/Sao_Paulo']);
        $base = '/projects/'.$project->code.'/goals';
        $choice = ['time' => '01:00:00', 'offset_seconds' => -7200];
        $payload = [...$this->payload($fixture), 'name' => 'Project DST Goal', 'target_date' => '2018-11-04',
            'scope_settings_version' => 0, 'date_resolutions' => ['target_date' => $choice]];
        $this->actingAs($fixture['user'])->getJson($base.'/date-resolution?date=2018-11-04&time=01:00:00&scope_settings_version=0')
            ->assertOk()->assertJsonPath('candidates.0.offset_seconds', -7200);
        $this->postJson($base, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $goal = Goal::query()->where('finance_scope_id', $project->finance_scope_id)->where('name', 'Project DST Goal')->firstOrFail();
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $project->finance_scope_id, 'entity_type' => 'goal',
            'entity_id' => $goal->id, 'field_key' => 'target_date', 'instant_utc' => '2018-11-04 03:00:00.000000', 'source_kind' => 'explicit_local']);
        $deposit = ['amount' => '100', 'recorded_on' => '2018-11-04', 'idempotency_key' => 'project-dst-deposit',
            'scope_settings_version' => 0, 'date_resolutions' => ['recorded_on' => $choice]];
        $invalid = $deposit;
        $invalid['date_resolutions']['recorded_on']['offset_seconds'] = -10800;
        $this->postJson($base.'/'.$goal->id.'/deposit', $invalid)->assertUnprocessable()->assertJsonValidationErrors('recorded_on');
        $this->assertSame('0.000', $goal->fresh()->deposit_amount);
        $this->postJson($base.'/'.$goal->id.'/deposit', $deposit)->assertRedirect()->assertSessionHasNoErrors();
        $history = \App\Models\GoalProgressHistory::query()->where('goal_id', $goal->id)->firstOrFail();
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $project->finance_scope_id, 'entity_type' => 'goal_progress_history',
            'entity_id' => $history->id, 'field_key' => 'recorded_on', 'instant_utc' => '2018-11-04 03:00:00.000000', 'source_kind' => 'explicit_local']);
        $this->postJson($base.'/'.$goal->id.'/deposit', $deposit)->assertRedirect();
        $this->assertSame('100.000', $goal->fresh()->deposit_amount);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $project->finance_scope_id)->update(['settings_version' => 1]);
        $this->getJson($base.'/date-resolution?date=2018-11-04&time=01:00:00&scope_settings_version=0')
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->actingAs(User::factory()->create())->getJson($base.'/date-resolution?date=2018-11-04&time=01:00:00&scope_settings_version=1')
            ->assertNotFound();
    }

    public function test_project_goal_forms_and_new_deposit_reject_old_scope_version(): void
    {
        $fixture = $this->projectGoalFixture(['goals.view', 'goals.create', 'goals.update', 'goals.deposit']);
        $url = '/projects/'.$fixture['project']->code.'/goals';
        $goal = $fixture['projectGoal'];
        $payload = $this->payload($fixture);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $fixture['project']->finance_scope_id)->update(['settings_version' => 1]);
        $this->actingAs($fixture['user'])->postJson($url, [...$payload, 'scope_settings_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->putJson($url.'/'.$goal->id, [...$payload, 'scope_settings_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $deposit = ['amount' => '10', 'recorded_on' => '2026-12-01', 'idempotency_key' => 'project-version-deposit'];
        $this->postJson($url.'/'.$goal->id.'/deposit', [...$deposit, 'scope_settings_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->assertSame('Project Goal', $goal->fresh()->name);
        $this->put($url.'/'.$goal->id, [...$payload, 'scope_settings_version' => 1])->assertSessionHasNoErrors();
        $this->post($url.'/'.$goal->id.'/deposit', [...$deposit, 'scope_settings_version' => 1])->assertSessionHasNoErrors();
        $this->post($url.'/'.$goal->id.'/deposit', [...$deposit, 'scope_settings_version' => 0])->assertSessionHasNoErrors();
        $this->assertSame('10.000', $goal->fresh()->deposit_amount);
    }

    public function test_paused_project_goals_remain_readable_but_reject_writes(): void
    {
        $fixture = $this->projectGoalFixture(['goals.view', 'goals.create', 'goals.update', 'goals.delete', 'goals.deposit']);
        $fixture['project']->update(['status' => 'paused']);
        $fixture['project']->financeScope->update(['status' => 'paused']);
        $base = '/projects/'.$fixture['project']->code.'/goals';
        $id = $fixture['projectGoal']->id;
        $this->actingAs($fixture['user'])->get($base)->assertOk();
        $this->post($base, [...$this->payload($fixture), 'name' => 'Blocked paused goal'])->assertNotFound();
        $this->put($base.'/'.$id, [...$this->payload($fixture), 'name' => 'Blocked goal edit'])->assertNotFound();
        $this->post($base.'/'.$id.'/deposit', ['amount' => '10.000', 'recorded_on' => '2026-07-01', 'idempotency_key' => 'paused-goal'])->assertNotFound();
        $this->delete($base.'/'.$id)->assertNotFound();
        $this->assertDatabaseMissing('goals', ['name' => 'Blocked paused goal']);
        $this->assertDatabaseHas('goals', ['id' => $id, 'name' => 'Project Goal', 'deleted_at' => null]);
    }

    public function test_project_goal_creation_supplies_scope_without_model_inference(): void
    {
        $fixture = $this->projectGoalFixture(['goals.create']);
        Goal::withoutEvents(fn () => $this->actingAs($fixture['user'])
            ->post('/projects/'.$fixture['project']->code.'/goals', [...$this->payload($fixture), 'name' => 'Explicit Project Goal'])
            ->assertSessionHasNoErrors());

        $this->assertDatabaseHas('goals', ['name' => 'Explicit Project Goal',
            'finance_scope_id' => $fixture['project']->finance_scope_id]);
    }

    public function test_project_goal_index_shows_project_goals_and_allowed_accounts(): void
    {
        $fixture = $this->projectGoalFixture(['accounts.global.use', 'goals.view']);

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/goals")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Goals')
                ->where('project.id', $fixture['project']->id)
                ->has('goals', 1)
                ->where('goals.0.name', 'Project Goal')
                ->where('goals.0.account.name', 'Project Wallet')
                ->has('accounts', 1)
                ->where('accounts.0.name', 'Project Wallet'));
    }

    public function test_project_goal_index_hides_global_accounts_without_global_use_permission(): void
    {
        $fixture = $this->projectGoalFixture(['goals.view']);

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/goals")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Goals')
                ->has('accounts', 1)
                ->where('accounts.0.name', 'Project Wallet'));
    }

    public function test_inactive_account_cannot_be_added_but_existing_goal_can_keep_it(): void
    {
        $fixture = $this->projectGoalFixture(['accounts.global.use', 'goals.create', 'goals.update', 'goals.view']);
        $fixture['projectAccount']->update(['is_active' => false]);
        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/goals')
            ->assertInertia(fn (Assert $page) => $page->has('accounts', 0)
                ->where('goals.0.account.id', $fixture['projectAccount']->id));
        $this->postJson('/projects/'.$fixture['project']->code.'/goals', [
            ...$this->payload($fixture), 'name' => 'New inactive account goal',
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertDatabaseMissing('goals', ['name' => 'New inactive account goal']);
        $this->put('/projects/'.$fixture['project']->code.'/goals/'.$fixture['projectGoal']->id, [
            ...$this->payload($fixture), 'name' => 'Updated existing goal',
        ])->assertSessionHasNoErrors();
        $this->assertSame($fixture['projectAccount']->id, $fixture['projectGoal']->fresh()->account_id);
        $otherGoal = Goal::create([
            'created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'account_id' => null, 'name' => 'Other goal',
            'opening_amount' => '0', 'target_amount' => '1000', 'deposit_amount' => '0', 'status' => 'active',
        ]);
        \Illuminate\Support\Facades\DB::table('goals')->where('id', $otherGoal->id)->update(['account_id' => $fixture['globalAccount']->id]);
        $this->putJson('/projects/'.$fixture['project']->code.'/goals/'.$otherGoal->id, $this->payload($fixture))
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $fixture['projectAccount']->delete();
        $this->put('/projects/'.$fixture['project']->code.'/goals/'.$fixture['projectGoal']->id, [
            ...$this->payload($fixture), 'name' => 'Keep archived account',
        ])->assertSessionHasNoErrors();
        $this->assertSame($fixture['projectAccount']->id, $fixture['projectGoal']->fresh()->account_id);
    }

    public function test_project_goal_rejects_personal_account_even_with_global_account_permission(): void
    {
        $fixture = $this->projectGoalFixture(['accounts.global.use', 'goals.create', 'goals.update', 'goals.view']);
        $otherUser = User::factory()->create();
        $personal = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($otherUser);
        $account = Account::create([
            'created_by_user_id' => $otherUser->id,
            'finance_scope_id' => $personal->id,
            'name' => 'Another personal wallet', 'opening_balance' => '0', 'currency' => 'VND',
        ]);
        $this->actingAs($fixture['user'])->postJson("/projects/{$fixture['project']->code}/goals", [
            ...$this->payload($fixture), 'account_id' => $account->id, 'name' => 'Cross scope goal',
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertDatabaseMissing('goals', ['name' => 'Cross scope goal']);
        $this->putJson("/projects/{$fixture['project']->code}/goals/{$fixture['projectGoal']->id}", [
            ...$this->payload($fixture), 'account_id' => $account->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertSame($fixture['projectAccount']->id, $fixture['projectGoal']->fresh()->account_id);
    }

    public function test_project_goals_reject_even_parent_organization_accounts(): void
    {
        $fixture = $this->projectGoalFixture(['accounts.global.use', 'goals.create', 'goals.view']);
        $organization = \App\Models\FinanceScope::create([
            'type' => 'organization', 'name' => 'Second Organization', 'code' => 'SECOND-ORG',
            'currency_code' => 'VND', 'owner_user_id' => $fixture['user']->id, 'created_by_user_id' => $fixture['user']->id, 'status' => 'active',
        ]);
        $fixture['project']->financeScope->update(['parent_scope_id' => $organization->id]);
        $account = Account::create([
            'created_by_user_id' => $fixture['user']->id, 'finance_scope_id' => $organization->id,
            'name' => 'Parent organization wallet', 'currency' => 'VND', 'opening_balance' => '0',
        ]);
        $this->actingAs($fixture['user'])->get("/projects/{$fixture['project']->code}/goals")
            ->assertInertia(fn (Assert $page) => $page->has('accounts', 1)
                ->where('accounts.0.name', 'Project Wallet'));
        $this->postJson("/projects/{$fixture['project']->code}/goals", [
            ...$this->payload($fixture), 'account_id' => $account->id, 'name' => 'Parent account goal',
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertDatabaseMissing('goals', ['name' => 'Parent account goal']);
        $this->postJson("/projects/{$fixture['project']->code}/goals", [
            ...$this->payload($fixture), 'account_id' => $fixture['globalAccount']->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
    }

    public function test_project_goal_mutations_use_route_project_and_validate_account_ownership(): void
    {
        $fixture = $this->projectGoalFixture([
            'accounts.global.use',
            'goals.create',
            'goals.delete',
            'goals.deposit',
            'goals.update',
            'goals.view',
        ]);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/goals", [
                ...$this->payload($fixture),
                'project_id' => $fixture['otherProject']->id,
                'name' => 'Created Project Goal',
            ])
            ->assertRedirect();

        $goal = Goal::where('name', 'Created Project Goal')->firstOrFail();
        $this->assertSame($fixture['project']->id, (int) $goal->project_id);
        $this->assertSame($fixture['projectAccount']->id, (int) $goal->account_id);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/goals", [
                ...$this->payload($fixture),
                'account_id' => $fixture['otherProjectAccount']->id,
            ])
            ->assertSessionHasErrors('account_id');

        $this->actingAs($fixture['user'])
            ->putJson("/projects/{$fixture['project']->code}/goals/{$goal->id}", [
                ...$this->payload($fixture),
                'name' => 'Updated Project Goal',
                'account_id' => $fixture['globalAccount']->id,
            ])
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');

        $this->assertSame('Created Project Goal', $goal->fresh()->name);
        $this->actingAs($fixture['user'])
            ->put("/projects/{$fixture['project']->code}/goals/{$goal->id}", [
                ...$this->payload($fixture), 'name' => 'Updated Project Goal',
            ])->assertSessionHasNoErrors();

        $goal->refresh();
        $this->assertSame('Updated Project Goal', $goal->name);
        $this->assertSame($fixture['projectAccount']->id, (int) $goal->account_id);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/goals/{$goal->id}/deposit", ['amount' => '125.000', 'recorded_on' => '2026-11-30', 'idempotency_key' => 'project-goal-progress'])
            ->assertRedirect();

        $this->assertSame('125.000', $goal->fresh()->deposit_amount);

        $this->actingAs($fixture['user'])
            ->delete("/projects/{$fixture['project']->code}/goals/{$fixture['globalGoal']->id}")
            ->assertNotFound();

        $this->actingAs($fixture['user'])
            ->delete("/projects/{$fixture['project']->code}/goals/{$goal->id}")
            ->assertRedirect();

        $this->assertSoftDeleted('goals', ['id' => $goal->id]);
    }

    /**
     * @param  list<string>  $permissions
     * @return array<string, mixed>
     */
    private function projectGoalFixture(array $permissions): array
    {
        $this->seed(PermissionSeeder::class);
        // Simulate an obsolete grant to verify it cannot cross scope boundaries.
        \App\Models\Permission::findOrCreate('accounts.global.use', 'web');

        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $otherProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $user = User::factory()->create();
        $role = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-goal-role',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permissions);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);

        $globalAccount = Account::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'name' => 'Global Wallet',
            'opening_balance' => '0.000',
        ]);
        $projectAccount = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
            'opening_balance' => '0.000',
        ]);
        $otherProjectAccount = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $otherProject->id,
            'finance_scope_id' => $otherProject->finance_scope_id,
            'name' => 'Other Project Wallet',
            'opening_balance' => '0.000',
        ]);

        $projectGoal = Goal::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $projectAccount->id,
            'name' => 'Project Goal',
            'opening_amount' => '100.000',
            'target_amount' => '1000.000',
            'deposit_amount' => '0.000',
            'status' => 'active',
        ]);
        Goal::create([
            'created_by_user_id' => $user->id,
            'project_id' => $otherProject->id,
            'finance_scope_id' => $otherProject->finance_scope_id,
            'account_id' => $otherProjectAccount->id,
            'name' => 'Other Project Goal',
            'opening_amount' => '100.000',
            'target_amount' => '1000.000',
            'deposit_amount' => '0.000',
            'status' => 'active',
        ]);
        $globalGoal = Goal::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $globalAccount->finance_scope_id,
            'account_id' => $globalAccount->id,
            'name' => 'Global Goal',
            'opening_amount' => '100.000',
            'target_amount' => '1000.000',
            'deposit_amount' => '0.000',
            'status' => 'active',
        ]);

        return [
            'user' => $user,
            'project' => $project,
            'otherProject' => $otherProject,
            'globalAccount' => $globalAccount,
            'projectAccount' => $projectAccount,
            'otherProjectAccount' => $otherProjectAccount,
            'projectGoal' => $projectGoal,
            'globalGoal' => $globalGoal,
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array<string, mixed>
     */
    private function payload(array $fixture): array
    {
        return [
            'account_id' => $fixture['projectAccount']->id,
            'name' => 'Project goal payload',
            'opening_amount' => '0.000',
            'target_amount' => '1000.000',
            'deposit_amount' => '0.000',
            'target_date' => '2026-12-31',
            'status' => 'active',
            'description' => null,
        ];
    }
}
