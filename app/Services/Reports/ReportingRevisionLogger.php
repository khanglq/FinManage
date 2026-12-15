<?php

namespace App\Services\Reports;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReportingRevisionLogger
{
    public function validateReason(?string $reason): void
    {
        if ($reason !== null && mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => __('validation.max.string', ['attribute' => 'reason', 'max' => 1000])]);
        }
    }

    public function record(int $scopeId, string $entity, int $entityId, string $action, User $actor, ?array $before, ?array $after, ?string $reason = null): void
    {
        $this->validateReason($reason);
        DB::table('finance_reporting_revisions')->insert([
            'finance_scope_id' => $scopeId, 'entity_type' => $entity, 'entity_id' => $entityId,
            'action' => $action, 'actor_user_id' => $actor->id,
            'reason' => $reason === null || trim($reason) === '' ? null : trim($reason),
            'before_state' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_state' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
