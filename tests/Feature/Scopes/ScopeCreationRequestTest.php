<?php

namespace Tests\Feature\Scopes;

use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Scopes\ScopeCreationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class ScopeCreationRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_creation_does_not_leave_a_request_record_or_partial_scope(): void
    {
        $user = User::factory()->create();
        $key = 'f6083381-937a-48b0-bdc8-36f64b152d09';

        try {
            app(ScopeCreationRequest::class)->run($user, 'team', $key, ['name' => 'Partial'], function (): FinanceScope {
                FinanceScope::create(['type' => 'team', 'name' => 'Partial', 'status' => 'active']);
                throw new RuntimeException('simulated failure');
            });
            $this->fail('The simulated failure must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('simulated failure', $exception->getMessage());
        }

        $this->assertDatabaseMissing('scope_creation_requests', ['request_key' => $key]);
        $this->assertDatabaseMissing('finance_scopes', ['name' => 'Partial']);
    }
}
