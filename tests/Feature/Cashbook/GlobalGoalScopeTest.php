<?php

namespace Tests\Feature\Cashbook;

use App\Models\Account;
use App\Models\Goal;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalGoalScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_account_and_goal_creation_supply_scope_without_model_inference(): void
    {
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $this->authorizeDefaultOrganizationForTest($actor, ['accounts.create', 'goals.create']);
        $scopeId = app(DefaultOrganizationScopeService::class)->id();

        Account::withoutEvents(fn () => $this->actingAs($actor)->post('/organizations/default-organization/accounts', [
            'name' => 'Explicit Organization Account', 'opening_balance' => '0', 'currency' => 'VND',
        ])->assertSessionHasNoErrors());
        Goal::withoutEvents(fn () => $this->actingAs($actor)->post('/organizations/default-organization/goals', [
            'name' => 'Explicit Organization Goal', 'opening_amount' => '0', 'target_amount' => '100',
        ])->assertSessionHasNoErrors());

        $this->assertDatabaseHas('accounts', ['name' => 'Explicit Organization Account', 'finance_scope_id' => $scopeId]);
        $this->assertDatabaseHas('goals', ['name' => 'Explicit Organization Goal', 'finance_scope_id' => $scopeId]);
    }

    public function test_organization_goal_routes_cannot_modify_a_personal_goal(): void
    {
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $this->authorizeDefaultOrganizationForTest($actor, ['goals.update', 'goals.delete', 'goals.deposit']);
        $goal = Goal::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'name' => 'Private goal', 'opening_amount' => '0', 'target_amount' => '100', 'deposit_amount' => '0']);
        $this->actingAs($actor)->put('/organizations/default-organization/goals/'.$goal->id, ['name' => 'Changed', 'opening_amount' => '0', 'target_amount' => '100'])->assertNotFound();
        $this->post('/organizations/default-organization/goals/'.$goal->id.'/deposit', ['amount' => '10'])->assertNotFound();
        $this->delete('/organizations/default-organization/goals/'.$goal->id)->assertNotFound();
        $this->assertDatabaseHas('goals', ['id' => $goal->id, 'name' => 'Private goal', 'deleted_at' => null]);
    }

    public function test_organization_goal_cannot_use_a_personal_account(): void
    {
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $account = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'name' => 'Private wallet', 'opening_balance' => '0']);
        $this->authorizeDefaultOrganizationForTest($actor, ['goals.create']);
        $this->actingAs($actor)->post('/organizations/default-organization/goals', ['account_id' => $account->id, 'name' => 'Wrong scope',
            'opening_amount' => '0', 'target_amount' => '100'])->assertSessionHasErrors('account_id');
    }
}
