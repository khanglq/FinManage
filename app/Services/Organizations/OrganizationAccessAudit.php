<?php

namespace App\Services\Organizations;

use App\Models\FinanceScope;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

final class OrganizationAccessAudit
{
    public function record(FinanceScope $scope, User $actor, string $action, ?int $targetUserId = null, ?int $roleId = null, ?int $invitationId = null, array $details = []): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Access audits must be written in the same transaction as the change.');
        }
        DB::table('finance_scope_access_audits')->insert([
            'finance_scope_id' => $scope->id, 'actor_user_id' => $actor->id, 'target_user_id' => $targetUserId,
            'role_id' => $roleId, 'invitation_id' => $invitationId, 'action' => $action,
            'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
