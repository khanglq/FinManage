<?php

namespace Tests\Feature\Teams;

use App\Enums\FinanceOperationStatus;
use App\Enums\FinanceOperationType;
use App\Models\FinanceOperation;
use App\Models\User;
use App\Services\Teams\FinanceIntentCoordinator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class FinanceIntentCoordinatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_intent_can_participate_in_an_existing_transaction(): void
    {
        $actor = User::factory()->create(['status' => 'active']);
        $key = (string) Str::uuid();
        $operation = DB::transaction(fn () => app(FinanceIntentCoordinator::class)->execute(
            $actor, FinanceOperationType::TeamContribution, $key, ['amount' => '50.000'], fn () => null,
            fn () => FinanceOperation::create(['type' => FinanceOperationType::TeamContribution,
                'status' => FinanceOperationStatus::PendingConfirmation, 'idempotency_key' => (string) Str::uuid(),
                'initiated_by_user_id' => $actor->id, 'occurred_at' => now()]),
        ));
        $this->assertDatabaseHas('finance_intent_claims', ['public_key' => $key, 'finance_operation_id' => $operation->id]);
    }

    public function test_replay_returns_the_same_operation_and_key_is_namespaced_by_intent_type(): void
    {
        $actor = User::factory()->create(['status' => 'active']);
        $key = (string) Str::uuid();
        $intent = ['team' => 101, 'amount' => '50000.000'];
        $create = fn (FinanceOperationType $type): FinanceOperation => FinanceOperation::create([
            'type' => $type, 'status' => FinanceOperationStatus::PendingConfirmation,
            'idempotency_key' => (string) Str::uuid(), 'initiated_by_user_id' => $actor->id, 'occurred_at' => now(),
        ]);
        $coordinator = app(FinanceIntentCoordinator::class);
        $first = $coordinator->execute($actor, FinanceOperationType::TeamSettlementPayment, $key, $intent,
            fn () => null, fn () => $create(FinanceOperationType::TeamSettlementPayment));
        $again = $coordinator->execute($actor, FinanceOperationType::TeamSettlementPayment, $key, $intent,
            fn () => null, fn () => $this->fail('A replay must not create another operation.'));
        $this->assertSame($first->id, $again->id);
        $contribution = $coordinator->execute($actor, FinanceOperationType::TeamContribution, $key, $intent,
            fn () => null, fn () => $create(FinanceOperationType::TeamContribution));
        $this->assertNotSame($first->id, $contribution->id);
        $this->assertSame(2, FinanceOperation::query()->where('initiated_by_user_id', $actor->id)->count());
        $this->expectException(ConflictHttpException::class);
        $coordinator->execute($actor, FinanceOperationType::TeamSettlementPayment, $key, [...$intent, 'amount' => '49999.000'],
            fn () => null, fn () => $this->fail('A changed intent must not create an operation.'));
    }
}
