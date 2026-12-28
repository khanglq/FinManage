<?php

namespace App\Services\Import;

use App\Enums\FinanceScopeType;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\TransactionImportBatch;
use App\Models\User;
use App\Modules\Cashbook\Application\RecordTransaction;
use App\Services\Projects\ProjectMemberAccessGuard;
use App\Services\Projects\ProjectScopeWriteLock;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;

final class CommitImport
{
    public function __construct(
        private readonly ImportScopeAccess $access,
        private readonly ImportBatchLookup $lookup,
        private readonly CsvBatchParser $parser,
        private readonly ImportRowValidator $rowValidator,
    ) {}

    public function handle(User $actor, ?Project $project, string $batchId, string $digest, ?FinanceScope $organization = null): TransactionImportBatch
    {
        $actor = User::query()->findOrFail($actor->id);
        $scope = $this->access->authorize($actor, $project, $organization);
        $batch = $this->lookup->handle($actor, $project, $batchId, $organization);
        $this->assertOwnerAndDigest($batch, $actor, $project, $scope, $digest);
        if ($batch->status !== 'committed') {
            $this->assertReady($batch);
            $this->validatedRows($batch, $actor, $project, $organization);
        }

        return DB::transaction(function () use ($actor, $project, $batchId, $digest, $organization, $scope): TransactionImportBatch {
            if ($project) {
                [$project, $lockedScope] = app(ProjectScopeWriteLock::class)->acquire($project, false);
            } else {
                app(ScopeWriteFence::class)->run([(int) $scope->id], static fn () => null, didWrite: static fn (): bool => false);
                $lockedScope = FinanceScope::query()->whereKey($scope->id)->lockForUpdate()->firstOrFail();
            }
            $batch = TransactionImportBatch::query()->lockForUpdate()->findOrFail($batchId);
            $actor = User::query()->findOrFail($actor->id);
            $scope = $this->access->authorize($actor, $project, $organization);
            abort_unless((int) $scope->id === (int) $lockedScope->id, 409);
            $this->assertOwnerAndDigest($batch, $actor, $project, $scope, $digest);
            if ($batch->status === 'committed') {
                return $batch;
            }
            $this->assertReady($batch);
            $snapshot = $batch->validation_snapshot['__scope_settings'] ?? null;
            if (! app(ImportScopeVersion::class)->matches($snapshot, $lockedScope, $project)) {
                throw ValidationException::withMessages(['batch' => __('lang.import_scope_settings_changed')]);
            }

            $scope = $lockedScope;
            if ($project) {
                app(ProjectMemberAccessGuard::class)->assertActiveScope($scope);
            } else {
                abort_unless($scope->type === FinanceScopeType::Organization && $scope->status === 'active', 404);
            }
            $rows = $this->validatedRows($batch, $actor, $project, $organization);
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($actor, (int) $scope->id);
            $permissionLock = app(ScopedPermissionReadLock::class);
            abort_unless($permissionLock->allows($actor, $scope, 'transactions.import')
                && $permissionLock->allows($actor, $scope, 'transactions.create'), 403);
            $accountIds = array_values(array_unique(array_map(fn (array $row): int => (int) $row['account_id'], $rows)));
            $leafIds = [];
            foreach ($rows as $row) {
                foreach (['sub_category_id'] as $key) {
                    if (! empty($row[$key])) {
                        $leafIds[] = (int) $row[$key];
                    }
                }
            }
            $leafIds = array_values(array_unique($leafIds));
            sort($accountIds);
            sort($leafIds);
            $guard->lockMasters($accountIds, $leafIds, $grants);
            $rows = $this->validatedRows($batch, $actor, $project, $organization);

            $ids = [];
            foreach ($rows as $row) {
                $transaction = $project
                    ? app(RecordTransaction::class)->handleProject($actor, $project, $row)
                    : app(RecordTransaction::class)->handle($actor, $scope, $row);
                $ids[] = $transaction->id;
            }
            $batch->forceFill(['status' => 'committed', 'transaction_ids' => $ids, 'committed_at' => now()])->save();

            return $batch->refresh();
        }, attempts: 3);
    }

    private function assertOwnerAndDigest(TransactionImportBatch $batch, User $actor, ?Project $project, FinanceScope $scope, string $digest): void
    {
        abort_unless((int) $batch->actor_user_id === (int) $actor->id && (int) $batch->finance_scope_id === (int) $scope->id
            && ($batch->project_id === null ? $project === null : $project !== null && (int) $batch->project_id === (int) $project->id), 404);
        if (! preg_match('/^[a-f0-9]{64}$/', $digest) || ! hash_equals($batch->file_digest, $digest)) {
            throw ValidationException::withMessages(['digest' => __('lang.import_digest_mismatch')]);
        }
    }

    private function assertReady(TransactionImportBatch $batch): void
    {
        if ($batch->status !== 'ready') {
            throw ValidationException::withMessages(['batch' => __('lang.import_not_ready')]);
        }
        if ($batch->expires_at->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['batch' => __('lang.import_expired')]);
        }
    }

    /** @return list<array<string, mixed>> */
    private function validatedRows(TransactionImportBatch $batch, User $actor, ?Project $project, ?FinanceScope $organization): array
    {
        $disk = Storage::disk('local');
        try {
            $available = $disk->exists($batch->storage_path) && $disk->size($batch->storage_path) <= $batch->byte_limit;
            $contents = $available ? $disk->get($batch->storage_path) : null;
        } catch (FilesystemException $exception) {
            $available = false;
            $contents = null;
        }
        if (! $available || ! is_string($contents)) {
            throw ValidationException::withMessages(['batch' => __('lang.import_file_missing')]);
        }
        if (! hash_equals($batch->file_digest, hash('sha256', $contents))) {
            throw ValidationException::withMessages(['digest' => __('lang.import_digest_mismatch')]);
        }
        $parsed = $this->parser->parse($contents, $project ? PreviewImport::PROJECT_HEADERS : PreviewImport::GLOBAL_HEADERS, $batch->row_limit, $batch->byte_limit);
        if ($parsed['errors'] !== [] || count($parsed['rows']) !== $batch->row_count) {
            throw ValidationException::withMessages(['batch' => __('lang.import_snapshot_invalid')]);
        }
        $rows = [];
        foreach ($parsed['rows'] as $row) {
            $data = $this->rowValidator->validate($actor, $project, $row['data'], $organization);
            $snapshot = $batch->validation_snapshot[(string) $row['line']] ?? null;
            if (! is_array($snapshot) || ($snapshot['account_id'] ?? null) !== (int) $data['account_id']
                || ($snapshot['account_currency'] ?? null) !== $data['expected_account_currency']) {
                throw ValidationException::withMessages(['batch' => __('lang.import_account_changed')]);
            }
            $rows[] = $data;
        }

        return $rows;
    }
}
