<?php

namespace App\Services\Import;

use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\TransactionImportBatch;
use App\Models\User;

final class ImportBatchLookup
{
    public function __construct(private readonly ImportScopeAccess $access) {}

    public function handle(User $actor, ?Project $project, string $batchId, ?FinanceScope $organization = null): TransactionImportBatch
    {
        $actor = User::query()->findOrFail($actor->id);
        $scope = $this->access->authorize($actor, $project, $organization);
        $batch = TransactionImportBatch::query()->findOrFail($batchId);
        abort_unless((int) $batch->actor_user_id === (int) $actor->id && (int) $batch->finance_scope_id === (int) $scope->id
            && ($batch->project_id === null ? $project === null : $project !== null && (int) $batch->project_id === (int) $project->id), 404);

        if ($batch->status === 'ready' && $batch->expires_at->lessThanOrEqualTo(now())) {
            TransactionImportBatch::query()->whereKey($batch->id)->where('status', 'ready')
                ->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
            $batch->refresh();
        }

        return $batch;
    }
}
