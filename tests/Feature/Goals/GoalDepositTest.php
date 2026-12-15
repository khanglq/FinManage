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
