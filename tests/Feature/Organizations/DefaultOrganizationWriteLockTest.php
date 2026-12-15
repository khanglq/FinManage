<?php

namespace Tests\Feature\Organizations;

use App\Http\Middleware\ResolveDefaultOrganizationFinanceContext;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DefaultOrganizationWriteLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_write_remains_in_transaction_with_scope_locked_and_archived_scope_is_rejected(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $scope = app(DefaultOrganizationScopeService::class)->getOrCreate();
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active']);
        Route::middleware(['web', 'auth', ResolveDefaultOrganizationFinanceContext::class])
            ->post('/test-default-organization-lock', fn () => response()->json([
                'transaction_level' => DB::transactionLevel(),
                'scope_id' => request()->attributes->get('financeScope')->id,
            ]));

        $this->actingAs($user)->postJson('/test-default-organization-lock')
            ->assertOk()->assertJsonPath('scope_id', $scope->id)
            ->assertJsonPath('transaction_level', 2);
        $scope->update(['status' => 'archived']);
        $this->postJson('/test-default-organization-lock')->assertNotFound();
    }
}
