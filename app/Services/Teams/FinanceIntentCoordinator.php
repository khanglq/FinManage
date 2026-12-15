<?php

namespace App\Services\Teams;

use App\Enums\FinanceOperationType;
use App\Models\FinanceOperation;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class FinanceIntentCoordinator
{
    /** Authorization is rechecked for both new intents and replay, inside the transaction. */
    public function execute(User $actor, FinanceOperationType $type, string $key, array $intent, callable $authorize, callable $create, ?callable $prepare = null, ?callable $authorizeReplay = null): FinanceOperation
    {
        $nested = DB::transactionLevel() !== 0;
        if ($key === '' || strlen($key) > 100) {
            throw new InvalidArgumentException('Invalid finance intent key.');
        }
        $digest = hash('sha256', json_encode($this->canonicalize($intent), JSON_THROW_ON_ERROR));
        try {
            return DB::transaction(function () use ($actor, $type, $key, $digest, $authorize, $create, $prepare, $authorizeReplay): FinanceOperation {
                $authorize();
                $claim = $this->claim($actor, $type, $key);
                if ($claim) {
                    $operation = $this->replay($claim, $digest);
                    if ($authorizeReplay) {
                        $authorizeReplay($operation);
                    }

                    return $operation;
                }
                $prepared = $prepare ? $prepare() : null;
                $claimId = DB::table('finance_intent_claims')->insertGetId([
                    'initiated_by_user_id' => $actor->id, 'operation_type' => $type->value, 'public_key' => $key,
                    'intent_digest' => $digest, 'finance_operation_id' => null, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $operation = $create($prepared);
                if (! $operation instanceof FinanceOperation || $operation->type !== $type || (int) $operation->initiated_by_user_id !== (int) $actor->id) {
                    throw new LogicException('Finance operation does not match the claimed intent.');
                }
                DB::table('finance_intent_claims')->where('id', $claimId)->update(['finance_operation_id' => $operation->id, 'updated_at' => now()]);

                return $operation;
            }, 3);
        } catch (QueryException $error) {
            // A caller-owned transaction must restart from a fresh snapshot on conflict.
            if ($nested || ! $this->isClaimUniqueConflict($error)) {
                throw $error;
            }

            return DB::transaction(function () use ($actor, $type, $key, $digest, $authorize, $authorizeReplay): FinanceOperation {
                $authorize();
                $claim = $this->claim($actor, $type, $key);
                if (! $claim) {
                    throw new LogicException('Conflicting finance intent could not be reloaded.');
                }

                $operation = $this->replay($claim, $digest);
                if ($authorizeReplay) {
                    $authorizeReplay($operation);
                }

                return $operation;
            }, 3);
        }
    }

    private function claim(User $actor, FinanceOperationType $type, string $key): ?object
    {
        return DB::table('finance_intent_claims')->where('initiated_by_user_id', $actor->id)
            ->where('operation_type', $type->value)->where('public_key', $key)->lockForUpdate()->first();
    }

    private function replay(object $claim, string $digest): FinanceOperation
    {
        if (! hash_equals($claim->intent_digest, $digest)) {
            throw new ConflictHttpException(__('lang.operation_key_conflict'));
        }
        if (! $claim->finance_operation_id) {
            throw new LogicException('Finance intent has no committed operation.');
        }

        return FinanceOperation::query()->findOrFail($claim->finance_operation_id);
    }

    private function canonicalize(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->canonicalize($value);
            }
        }

        return $data;
    }

    private function isClaimUniqueConflict(QueryException $error): bool
    {
        $message = strtolower($error->getMessage());
        $state = (string) ($error->errorInfo[0] ?? $error->getCode());

        return in_array($state, ['23000', '23505'], true)
            && (str_contains($message, 'finance_intent_claim_unique')
                || (str_contains($message, 'finance_intent_claims.initiated_by_user_id')
                    && str_contains($message, 'finance_intent_claims.operation_type')
                    && str_contains($message, 'finance_intent_claims.public_key')));
    }
}
