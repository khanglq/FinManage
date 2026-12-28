<?php

namespace App\Services\Import;

use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\TransactionImportBatch;
use App\Models\User;
use App\Services\Projects\ProjectScopeWriteLock;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Support\Facades\DB;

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
            return DB::transaction(function () use ($batch, $scope, $project, $actor): TransactionImportBatch {
                if ($project) {
                    [$project, $lockedScope] = app(ProjectScopeWriteLock::class)->acquire($project, false);
                } else {
                    app(ScopeWriteFence::class)->run([(int) $scope->id], static fn () => null, didWrite: static fn (): bool => false);
                    $lockedScope = FinanceScope::query()->lockForUpdate()->findOrFail($scope->id);
                }
                $actor = User::query()->findOrFail($actor->id);
                $authorized = $this->access->authorize($actor, $project, $project ? null : $lockedScope);
                abort_unless((int) $authorized->id === (int) $lockedScope->id, 404);
                $current = TransactionImportBatch::query()->lockForUpdate()->findOrFail($batch->id);
                abort_unless((int) $current->actor_user_id === (int) $actor->id
                    && (int) $current->finance_scope_id === (int) $lockedScope->id
                    && ($current->project_id === null ? $project === null : $project !== null && (int) $current->project_id === (int) $project->id), 404);
                TransactionImportBatch::query()->whereKey($current->id)->where('status', 'ready')
                    ->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);

                return $current->refresh();
            }, attempts: 3);
        }

        return $batch;
    }
}
