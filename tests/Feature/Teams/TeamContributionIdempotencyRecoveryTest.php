<?php

namespace Tests\Feature\Teams;

use App\Enums\FinanceOperationStatus;
use App\Enums\FinanceOperationType;
use App\Models\FinanceOperation;
use App\Models\User;
use App\Services\Teams\TeamContributionIdempotencyService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TeamContributionIdempotencyRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_replay_rechecks_authorization_before_returning_operation(): void
    {
        $actor = User::factory()->create(['status' => 'active']);
        $key = (string) Str::uuid();
        $service = app(TeamContributionIdempotencyService::class);
        $create = fn () => FinanceOperation::create(['type' => FinanceOperationType::TeamContribution,
            'status' => FinanceOperationStatus::PendingConfirmation, 'idempotency_key' => (string) Str::uuid(),
            'initiated_by_user_id' => $actor->id, 'occurred_at' => now()]);
        $first = $service->execute($actor, FinanceOperationType::TeamContribution, $key, ['amount' => '50.000'], fn () => null, $create);
        try {
            $service->execute($actor, FinanceOperationType::TeamContribution, $key, ['amount' => '50.000'],
                fn () => abort(403), fn () => $this->fail('Unauthorized replay must not create an operation.'));
            $this->fail('Replay must check current permission.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame(1, FinanceOperation::query()->where('initiated_by_user_id', $actor->id)->count());
        $this->assertSame(FinanceOperationStatus::PendingConfirmation, $first->fresh()->status);
    }

    public function test_unrelated_database_error_is_not_treated_as_a_duplicate_intent(): void
    {
        $actor = User::factory()->create(['status' => 'active']);
        $error = new QueryException('sqlite', 'select 1', [], new PDOException('disk I/O error', 0));
        try {
            app(TeamContributionIdempotencyService::class)->execute($actor, FinanceOperationType::TeamContribution,
                (string) Str::uuid(), ['amount' => '50.000'], fn () => throw $error,
                fn () => $this->fail('A database error must not create an operation.'));
            $this->fail('The database error must be propagated.');
        } catch (QueryException $caught) {
            $this->assertSame($error, $caught);
        }
    }
}
