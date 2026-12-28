<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ScopeCreationRequest
{
    /** @param array<string, mixed> $payload */
    public function run(User $actor, string $type, ?string $key, array $payload, callable $create): FinanceScope
    {
        if ($key === null) {
            return $create();
        }

        $hash = hash('sha256', json_encode($this->canonicalize($payload), JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $type, $key, $hash, $create): FinanceScope {
            DB::table('scope_creation_requests')->insertOrIgnore([
                'user_id' => $actor->id,
                'scope_type' => $type,
                'request_key' => $key,
                'payload_hash' => $hash,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $query = DB::table('scope_creation_requests')
                ->where('user_id', $actor->id)->where('scope_type', $type)->where('request_key', $key);
            $record = (clone $query)->lockForUpdate()->first();
            if (! $record || ! hash_equals($record->payload_hash, $hash)) {
                throw ValidationException::withMessages(['creation_request_id' => __('lang.scope_creation_request_conflict')]);
            }
            if ($record->finance_scope_id !== null) {
                return FinanceScope::query()->findOrFail($record->finance_scope_id);
            }

            $scope = $create();
            $query->update(['finance_scope_id' => $scope->id, 'updated_at' => now()]);

            return $scope;
        });
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }
        return array_map(fn ($item) => $this->canonicalize($item), $value);
    }
}
