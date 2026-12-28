<?php

namespace Tests\Feature\Teams;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PermissionScopeContext;
use App\Services\Scopes\ScopeAccessService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamScopeCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_retrying_the_same_creation_request_does_not_create_a_second_team(): void
    {
        $this->seed(PermissionSeeder::class);
        $creator = User::factory()->create(['status' => 'active']);
        $data = [
            'name' => 'Retry-safe team',
            'creation_request_id' => 'd6083381-937a-48b0-bdc8-36f64b152d09',
        ];

        $first = $this->actingAs($creator)->post('/teams', $data)->assertRedirect();
        $second = $this->actingAs($creator)->post('/teams', $data)->assertRedirect();

        $this->assertSame($first->headers->get('Location'), $second->headers->get('Location'));
        $this->assertSame(1, FinanceScope::query()
            ->where('type', FinanceScopeType::Team->value)
            ->where('name', 'Retry-safe team')->count());
    }

    public function test_reusing_creation_request_with_different_data_is_rejected(): void
    {
        $this->seed(PermissionSeeder::class);
        $creator = User::factory()->create(['status' => 'active']);
        $data = ['name' => 'Original', 'creation_request_id' => 'a6083381-937a-48b0-bdc8-36f64b152d09'];

        $this->actingAs($creator)->post('/teams', $data)->assertRedirect();
        $this->actingAs($creator)->postJson('/teams', [...$data, 'name' => 'Different'])
            ->assertUnprocessable()->assertJsonValidationErrors('creation_request_id');
        $this->assertDatabaseMissing('finance_scopes', ['type' => 'team', 'name' => 'Different']);
    }

    public function test_creation_request_keys_are_scoped_to_the_user(): void
    {
        $this->seed(PermissionSeeder::class);
        $first = User::factory()->create(['status' => 'active']);
        $second = User::factory()->create(['status' => 'active']);
        $data = ['name' => 'Same request key', 'creation_request_id' => '96083381-937a-48b0-bdc8-36f64b152d09'];

        $firstResponse = $this->actingAs($first)->post('/teams', $data)->assertRedirect();
        $secondResponse = $this->actingAs($second)->post('/teams', $data)->assertRedirect();
        $this->assertNotSame($firstResponse->headers->get('Location'), $secondResponse->headers->get('Location'));
        $this->assertSame(2, FinanceScope::query()->where('type', 'team')->where('name', 'Same request key')->count());
    }

    public function test_authenticated_user_can_create_team_without_global_permission(): void
    {
        $this->seed(PermissionSeeder::class);
        $creator = User::factory()->create(['status' => 'active']);

        $this->actingAs($creator)
            ->post('/teams', [
                'name' => 'Badminton Team',
                'description' => 'Weekly badminton group',
            ])
            ->assertRedirect();

        $team = FinanceScope::query()
            ->where('type', FinanceScopeType::Team->value)
            ->where('name', 'Badminton Team')
            ->firstOrFail();

        $this->assertNull($team->parent_scope_id);
        $this->assertSame($creator->id, $team->owner_user_id);
        $this->assertDatabaseHas('finance_scope_members', [
            'finance_scope_id' => $team->id,
            'user_id' => $creator->id,
            'status' => 'active',
        ]);

        $role = Role::query()
            ->where('finance_scope_id', $team->id)
            ->where('name', 'team-owner')
            ->firstOrFail();

        $this->assertDatabaseHas('model_has_roles', [
            'finance_scope_id' => $team->id,
            'role_id' => $role->id,
            'model_type' => User::class,
            'model_id' => $creator->id,
        ]);

        $context = app(PermissionScopeContext::class);

        $this->assertTrue($context->runForScope($team, function () use ($creator): bool {
            $creator->unsetRelation('roles');

            return $creator->can('teams.members.manage');
        }));
        $this->assertFalse($context->runSystem(function () use ($creator): bool {
            $creator->unsetRelation('roles');

            return $creator->can('teams.members.manage');
        }));
    }

    public function test_team_owner_can_access_only_own_team_scope(): void
    {
        $this->seed(PermissionSeeder::class);
        $ownerA = User::factory()->create(['status' => 'active']);
        $ownerB = User::factory()->create(['status' => 'active']);
        $teamA = app(TeamScopeService::class)->createTeam($ownerA, ['name' => 'Team A']);
        $teamB = app(TeamScopeService::class)->createTeam($ownerB, ['name' => 'Team B']);

        $access = app(ScopeAccessService::class);

        $this->assertTrue($access->canAccess($ownerA, $teamA));
        $this->assertFalse($access->canAccess($ownerA, $teamB));
        $this->assertSame(
            [$teamA->id],
            $access->accessibleScopes($ownerA, FinanceScopeType::Team->value)->pluck('id')->all(),
        );
    }
}
