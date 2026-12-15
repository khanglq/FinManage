<?php

namespace Tests\Feature\Teams;

use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TeamCodeGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_teams_without_an_explicit_code_receive_distinct_url_safe_codes(): void
    {
        $this->seed(PermissionSeeder::class);
        $creator = User::factory()->create();
        $service = app(TeamScopeService::class);
        $first = $service->createTeam($creator, ['name' => 'Đội tài chính']);
        $second = $service->createTeam($creator, ['name' => 'Đội tài chính']);
        $this->assertMatchesRegularExpression('/^[a-z][a-z0-9-]*$/', $first->code);
        $this->assertNotSame($first->code, $second->code);
    }

    public function test_team_code_url_resolves_authorized_team_and_does_not_grant_outsider_access(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Cash Team', 'code' => 'cash-team']);
        $this->actingAs($owner)->get('/teams/cash-team')->assertOk()
            ->assertInertia(fn ($page) => $page->where('team.id', $team->id)->where('team.code', 'cash-team'));
        $this->get('/teams/'.$team->id)->assertNotFound();
        $this->actingAs(User::factory()->create())->get('/teams/cash-team')->assertNotFound();
    }

    public function test_explicit_team_code_rejects_case_insensitive_duplicates(): void
    {
        $this->seed(PermissionSeeder::class);
        $creator = User::factory()->create();
        $service = app(TeamScopeService::class);
        $service->createTeam($creator, ['name' => 'First', 'code' => 'Cash-Team']);
        $this->expectException(ValidationException::class);
        $service->createTeam($creator, ['name' => 'Second', 'code' => 'cash-team']);
    }

    public function test_numeric_codes_are_rejected_to_avoid_id_ambiguity(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->expectException(ValidationException::class);
        app(TeamScopeService::class)->createTeam(User::factory()->create(), ['name' => 'Numeric', 'code' => '123']);
    }

    public function test_database_prevents_duplicate_team_codes_even_when_model_validation_is_bypassed(): void
    {
        $this->seed(PermissionSeeder::class);
        $creator = User::factory()->create();
        app(TeamScopeService::class)->createTeam($creator, ['name' => 'One', 'code' => 'Unique-Team']);
        $this->expectException(QueryException::class);
        FinanceScope::create(['type' => 'team', 'name' => 'Bypass', 'code' => 'unique-team', 'status' => 'active',
            'owner_user_id' => $creator->id, 'created_by_user_id' => $creator->id]);
    }

    public function test_code_of_archived_team_remains_reserved(): void
    {
        $this->seed(PermissionSeeder::class);
        $creator = User::factory()->create();
        $service = app(TeamScopeService::class);
        $team = $service->createTeam($creator, ['name' => 'First', 'code' => 'Reserved-Team']);
        $team->delete();
        $this->expectException(ValidationException::class);
        $service->createTeam($creator, ['name' => 'Second', 'code' => 'reserved-team']);
    }

    public function test_duplicate_and_numeric_codes_are_reported_on_the_form_field(): void
    {
        $this->seed(PermissionSeeder::class);
        $creator = User::factory()->create();
        app(TeamScopeService::class)->createTeam($creator, ['name' => 'Original', 'code' => 'Existing-Team']);
        $this->actingAs($creator)->postJson('/teams', ['name' => 'Duplicate', 'code' => 'existing-team'])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson('/teams', ['name' => 'Numeric', 'code' => '123'])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
    }
    public function test_legacy_team_without_code_is_converted_and_recorded(): void
    {
        $owner = User::factory()->create();
        $team = FinanceScope::create(['type' => 'team', 'name' => 'Legacy', 'code' => null, 'status' => 'active',
            'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
        (require database_path('migrations/2026_12_01_000011_guard_project_code.php'))->up();
        $team->refresh();
        $this->assertMatchesRegularExpression('/^team-legacy-[a-f0-9]{12}$/', $team->code);
        $this->assertDatabaseHas('workspace_code_migration_log', [
            'workspace_type' => 'team', 'workspace_id' => $team->id, 'old_code' => null, 'new_code' => $team->code,
        ]);
        (require database_path('migrations/2026_12_01_000011_guard_project_code.php'))->up();
        $this->assertDatabaseCount('workspace_code_migration_log', 1);
    }

}
