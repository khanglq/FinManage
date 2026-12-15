<?php

namespace Tests\Feature\Personal;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonalFinanceScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_gets_one_active_personal_finance_scope(): void
    {
        $user = User::factory()->create();

        $scopeA = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scopeB = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);

        $this->assertTrue($scopeA->is($scopeB));
        $this->assertSame(FinanceScopeType::Personal, $scopeA->type);
        $this->assertSame($user->id, $scopeA->owner_user_id);
        $this->assertSame($user->id, $scopeA->created_by_user_id);
        $this->assertSame('active', $scopeA->status);
        $this->assertSame(1, FinanceScope::query()
            ->where('type', FinanceScopeType::Personal->value)
            ->where('owner_user_id', $user->id)
            ->where('status', 'active')
            ->count());
    }

    public function test_personal_finance_dashboard_creates_scope_without_rbac(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/personal/finance')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Personal/Dashboard')
                ->where('scope.type', FinanceScopeType::Personal->value)
                ->where('scope.owner_user_id', $user->id));

        $scope = FinanceScope::query()
            ->where('type', FinanceScopeType::Personal->value)
            ->where('owner_user_id', $user->id)
            ->sole();

        $this->assertFalse(DB::table('model_has_roles')
            ->where('model_type', User::class)
            ->where('model_id', $user->id)
            ->where('finance_scope_id', $scope->id)
            ->exists());
    }
}
