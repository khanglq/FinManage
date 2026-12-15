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
