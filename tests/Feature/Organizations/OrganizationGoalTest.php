<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\FinanceScopeMember;
use App\Models\Goal;
use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\OrganizationLifecycleService;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\Scopes\WorkspaceEntryResolver;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationGoalTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_goal_url_is_not_available(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->authorizeDefaultOrganizationForTest($user, ['goals.view', 'goals.create']);
        $this->actingAs($user)->get('/goals')->assertNotFound();
        $this->post('/goals', [])->assertStatus(405);
    }

    public function test_goal_operations_are_scoped_and_archiving_blocks_writes(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $service = app(OrganizationScopeService::class);
        $one = $service->create($owner, ['name' => 'One', 'code' => 'GOAL-ORG-ONE']);
        $two = $service->create($owner, ['name' => 'Two', 'code' => 'GOAL-ORG-TWO']);
        $account = Account::create(['finance_scope_id' => $one->id, 'created_by_user_id' => $owner->id,
            'name' => 'One account', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $otherAccount = Account::create(['finance_scope_id' => $two->id, 'created_by_user_id' => $owner->id,
            'name' => 'Other account', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $base = '/organizations/GOAL-ORG-ONE/goals';
        $this->actingAs($owner)->post($base, ['name' => 'Goal one', 'opening_amount' => '0', 'target_amount' => '100', 'account_id' => $account->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $goal = Goal::where('name', 'Goal one')->firstOrFail();
        $this->assertSame($one->id, $goal->finance_scope_id);
        $this->postJson($base, ['name' => 'Wrong account', 'opening_amount' => '0', 'target_amount' => '100', 'account_id' => $otherAccount->id])
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->post("$base/{$goal->id}/deposit", ['amount' => '25', 'recorded_on' => '2026-12-07', 'idempotency_key' => 'org-goal-1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('25.000', $goal->fresh()->deposit_amount);
        $this->put("$base/{$goal->id}", ['name' => 'Goal edited', 'opening_amount' => '10', 'target_amount' => '200', 'account_id' => $account->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('25.000', $goal->fresh()->deposit_amount);
        $this->assertSame('Goal edited', $goal->fresh()->name);
        $account->update(['is_active' => false]);
        $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->where('accounts.0.id', $account->id)->where('accounts.0.assignable', false));
        $this->put($base.'/'.$goal->id, ['name' => 'Keep inactive account', 'opening_amount' => '10', 'target_amount' => '200', 'account_id' => $account->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($base, ['name' => 'Cannot use inactive account', 'opening_amount' => '0', 'target_amount' => '100', 'account_id' => $account->id])
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->postJson('/organizations/GOAL-ORG-TWO/goals/'.$goal->id.'/deposit', ['amount' => '1', 'recorded_on' => '2026-12-07', 'idempotency_key' => 'wrong-org'])
            ->assertNotFound();
        $this->get('/organizations/GOAL-ORG-TWO/goals')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Goals/Index')->has('goals', 0)->where('goalBasePath', '/organizations/GOAL-ORG-TWO/goals'));
        $this->putJson('/organizations/GOAL-ORG-TWO/goals/'.$goal->id, ['name' => 'Cross scope', 'opening_amount' => '0', 'target_amount' => '100'])->assertNotFound();
        $lifecycle = app(OrganizationLifecycleService::class);
        $lifecycle->update($owner, $one, $one->name, 'archived', $lifecycle->version($one));
        $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->where('activeScope.writable', false)->has('goals', 1));
        $this->postJson($base, ['name' => 'Blocked', 'opening_amount' => '0', 'target_amount' => '100'])->assertNotFound();
        $this->postJson("$base/{$goal->id}/deposit", ['amount' => '1', 'recorded_on' => '2026-12-07', 'idempotency_key' => 'blocked'])
            ->assertNotFound();
        $this->assertSame('25.000', $goal->fresh()->deposit_amount);
    }

    public function test_system_admin_without_organization_membership_cannot_read_goals(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Private goals', 'code' => 'GOALS-PRIVATE']);
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->actingAs($admin)->get('/organizations/'.$scope->code.'/goals')->assertNotFound();
    }

    public function test_reader_cannot_write_and_revoked_membership_blocks_read(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $reader = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Reader', 'code' => 'GOALS-READER']);
        $member = FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $reader->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'goal-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('goals.view');
        app(PermissionProvider::class)->assignRole($reader, $scope, $role->id);
        $base = '/organizations/GOALS-READER/goals';
        $this->assertSame($base, app(WorkspaceEntryResolver::class)->organization($reader, $scope));

        $this->actingAs($reader)->get($base)->assertOk();
        $this->postJson($base, ['name' => 'Forbidden', 'opening_amount' => '0', 'target_amount' => '100'])->assertForbidden();
        $this->postJson($base, ['name' => ''])->assertForbidden();
        $this->assertDatabaseMissing('goals', ['finance_scope_id' => $scope->id, 'name' => 'Forbidden']);
        $member->update(['status' => 'inactive']);
        $this->get($base)->assertNotFound();
    }
}
