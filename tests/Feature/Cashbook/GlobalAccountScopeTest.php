<?php

namespace Tests\Feature\Cashbook;

use App\Models\Account;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalAccountScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_account_routes_cannot_read_or_modify_another_personal_scope(): void
    {
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $this->authorizeDefaultOrganizationForTest($actor, ['accounts.view', 'transactions.view', 'accounts.update', 'accounts.delete']);
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $account = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'name' => 'Private wallet', 'opening_balance' => '100', 'currency' => 'VND']);
        $this->actingAs($actor)->get('/organizations/default-organization/accounts/'.$account->id)->assertNotFound();
        $this->put('/organizations/default-organization/accounts/'.$account->id, ['name' => 'Changed', 'opening_balance' => '0'])->assertNotFound();
        $this->delete('/organizations/default-organization/accounts/'.$account->id)->assertNotFound();
        $this->assertDatabaseHas('accounts', ['id' => $account->id, 'name' => 'Private wallet', 'deleted_at' => null]);
    }

    public function test_organization_account_routes_cannot_read_or_modify_a_team_account(): void
    {
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $this->authorizeDefaultOrganizationForTest($actor, ['accounts.view', 'transactions.view', 'accounts.update', 'accounts.delete']);
        $owner = User::factory()->create();
        $scope = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Private team']);
        $account = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'name' => 'Team wallet', 'opening_balance' => '100', 'currency' => 'VND']);
        $this->actingAs($actor)->get('/organizations/default-organization/accounts/'.$account->id)->assertNotFound();
        $this->put('/organizations/default-organization/accounts/'.$account->id, ['name' => 'Changed', 'opening_balance' => '0'])->assertNotFound();
        $this->delete('/organizations/default-organization/accounts/'.$account->id)->assertNotFound();
        $this->assertDatabaseHas('accounts', ['id' => $account->id, 'name' => 'Team wallet', 'deleted_at' => null]);
    }
}
