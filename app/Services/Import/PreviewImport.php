<?php

namespace App\Services\Import;

use App\Services\Backup\PrivateFileLock;
use App\Enums\FinanceScopeType;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Services\Projects\ProjectMemberAccessGuard;
use App\Services\Projects\ProjectScopeWriteLock;
use App\Services\Scopes\ScopeWriteFence;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\TransactionImportBatch;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PreviewImport
{
    public const GLOBAL_HEADERS = ['account_id', 'sub_category_id', 'type', 'name', 'amount', 'transaction_date', 'due_date', 'reference', 'description'];

    public const PROJECT_HEADERS = ['account_id', 'sub_category_id', 'type', 'name', 'amount', 'transaction_date', 'due_date', 'reference', 'description'];

    public function __construct(
        private readonly ImportScopeAccess $access,
        private readonly CsvBatchParser $parser,
        private readonly ImportRowValidator $rowValidator,
    ) {}

    public function handle(User $actor, ?Project $project, string $contents, string $originalName, ?FinanceScope $organization = null): TransactionImportBatch
    {
        $scope = $this->access->authorize($actor, $project, $organization);
        $limits = CsvImportLimits::fromConfig((array) config('finmanage.import_csv'));
        $parsed = $this->parser->parse($contents, $project ? self::PROJECT_HEADERS : self::GLOBAL_HEADERS, $limits->maxRows, $limits->maxBytes);
        if (collect($parsed['errors'])->contains(fn (array $error): bool => $error['code'] === 'file_too_large')) {
            throw ValidationException::withMessages(['csvfile' => __('validation.max.file', ['attribute' => 'csvfile', 'max' => intdiv($limits->maxBytes, 1024)])]);
        }

        return DB::transaction(function () use ($actor, $project, $organization, $scope, $parsed, $limits, $contents, $originalName): TransactionImportBatch {
            if ($project) {
                [$project, $scope] = app(ProjectScopeWriteLock::class)->acquire($project, false);
            } else {
                app(ScopeWriteFence::class)->run([(int) $scope->id], static fn () => null, didWrite: static fn (): bool => false);
                $scope = FinanceScope::query()->lockForUpdate()->findOrFail($scope->id);
            }
            if ($project) {
                abort_unless($project->status === 'active', 404);
                app(ProjectMemberAccessGuard::class)->assertActiveScope($scope);
            } else {
                abort_unless($scope->type === FinanceScopeType::Organization && $scope->status === 'active', 404);
            }
            $actor = User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $scope->id);
            $this->access->authorize($actor, $project, $project ? null : $scope);
            $permissions = app(ScopedPermissionReadLock::class);
            abort_unless($permissions->allows($actor, $scope, 'transactions.import') && $permissions->allows($actor, $scope, 'transactions.create'), 403);

            $errors = $parsed['errors'];
            $snapshot = ['__scope_settings' => app(ImportScopeVersion::class)->capture($scope, $project)];
            foreach ($parsed['rows'] as $row) {
                try {
                    $validated = $this->rowValidator->validate($actor, $project, $row['data'], $project ? null : $scope);
                    $snapshot[(string) $row['line']] = ['account_id' => (int) $validated['account_id'],
                        'account_currency' => $validated['expected_account_currency']];
                } catch (ValidationException $exception) {
                    $messages = $exception->errors();
                    $field = (string) array_key_first($messages);
                    $errors[] = ['line' => $row['line'], 'code' => 'validation', 'field' => $field, 'message' => $messages[$field][0]];
                }
            }
            usort($errors, fn (array $a, array $b): int => $a['line'] <=> $b['line']);
            $id = (string) Str::uuid();
            $key = 'import-batches/'.$id.'.csv';
            $this->storeNewFile($key, $contents);
            $rowCount = count($parsed['rows']) + count(array_filter($parsed['errors'], fn (array $error): bool => in_array($error['code'], ['column_count', 'row_limit'], true)));
            $name = basename(str_replace('\\', '/', $originalName));

            return TransactionImportBatch::create([
                'id' => $id, 'finance_scope_id' => $scope->id, 'project_id' => $project?->id, 'actor_user_id' => $actor->id,
                'file_digest' => hash('sha256', $contents), 'storage_path' => $key,
                'original_name' => mb_substr($name ?: 'import.csv', 0, 255), 'status' => $errors === [] ? 'ready' : 'invalid',
                'row_count' => $rowCount, 'errors' => $errors, 'validation_snapshot' => $snapshot,
                'transaction_ids' => [], 'row_limit' => $limits->maxRows,
                'byte_limit' => $limits->maxBytes, 'expires_at' => now()->addHours($limits->ttlHours),
            ]);
        }, attempts: 3);
    }

    private function storeNewFile(string $key, string $contents): void
    {
        if (config('filesystems.disks.local.driver') !== 'local') {
            throw new RuntimeException('CSV staging requires private local storage.');
        }
        $disk = Storage::disk('local');
        app(PrivateFileLock::class)->run($disk->path(''), LOCK_SH, function () use ($disk, $key, $contents): void {
            $path = $disk->path($key);
            File::ensureDirectoryExists(dirname($path));
            $stream = @fopen($path, 'xb');
            if ($stream === false) {
                throw new RuntimeException('Unable to create the private CSV staging file.');
            }
            try {
                $offset = 0;
                $length = strlen($contents);
                while ($offset < $length) {
                    $written = fwrite($stream, substr($contents, $offset));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Unable to write the private CSV staging file.');
                    }
                    $offset += $written;
                }
            } finally {
                fclose($stream);
            }
        });
    }
}
