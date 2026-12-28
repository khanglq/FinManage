<?php

namespace App\Http\Controllers;

use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\TransactionImportBatch;
use App\Services\Import\CommitImport;
use App\Services\Import\CsvBatchParser;
use App\Services\Import\CsvImportLimits;
use App\Services\Import\ImportBatchFeature;
use App\Services\Import\ImportBatchLookup;
use App\Services\Import\ImportScopeAccess;
use App\Services\Import\PreviewImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class TransactionImportBatchController extends Controller
{
    public function previewProject(Request $request, Project $project): JsonResponse
    {
        return $this->preview($request, $project);
    }

    public function showProject(Request $request, Project $project, string $batch): JsonResponse
    {
        return $this->show($request, $project, $batch);
    }

    public function commitProject(Request $request, Project $project, string $batch): JsonResponse
    {
        return $this->commit($request, $project, $batch);
    }

    public function previewOrganization(Request $request, FinanceScope $organization): JsonResponse
    {
        return $this->preview($request, null, $organization);
    }

    public function showOrganization(Request $request, FinanceScope $organization, string $batch): JsonResponse
    {
        return $this->show($request, null, $batch, $organization);
    }

    public function commitOrganization(Request $request, FinanceScope $organization, string $batch): JsonResponse
    {
        return $this->commit($request, null, $batch, $organization);
    }

    public function templateOrganization(Request $request, FinanceScope $organization): StreamedResponse
    {
        app(ImportScopeAccess::class)->authorize($request->user(), null, $organization);

        try { $date = app(\App\Services\Scopes\BusinessClock::class)->today($organization->business_timezone); }
        catch (\InvalidArgumentException) { abort(409, __('lang.business_timezone_unknown')); }

        return response()->streamDownload(function () use ($date): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                return;
            }

            fputcsv($output, ['account_id', 'sub_category_id', 'type', 'name', 'amount', 'transaction_date', 'due_date', 'reference', 'description']);
            fputcsv($output, ['1', '1', 'expense', 'Sample expense', '100000.000', $date, '', 'SAMPLE-001', 'Template row']);
            fclose($output);
        }, 'finmanage-transactions-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function preview(Request $request, ?Project $project, ?FinanceScope $organization = null): JsonResponse
    {
        app(ImportBatchFeature::class)->assertAvailable($project);
        app(ImportScopeAccess::class)->authorize($request->user(), $project, $organization);
        $limits = CsvImportLimits::fromConfig((array) config('finmanage.import_csv'));
        $request->validate(['csvfile' => ['required', 'file', 'mimes:csv,txt', 'max:'.intdiv($limits->maxBytes, 1024)]]);
        $file = $request->file('csvfile');
        if ($file->getSize() === false || $file->getSize() > $limits->maxBytes) {
            throw ValidationException::withMessages(['csvfile' => __('validation.max.file', ['attribute' => 'csvfile', 'max' => intdiv($limits->maxBytes, 1024)])]);
        }
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            throw ValidationException::withMessages(['csvfile' => __('lang.csv_unreadable')]);
        }
        $batch = $this->withRetryNotice(fn () => app(PreviewImport::class)
            ->handle($request->user(), $project, $contents, $file->getClientOriginalName(), $organization));

        return response()->json($this->payload($batch), 201);
    }

    private function show(Request $request, ?Project $project, string $id, ?FinanceScope $organization = null): JsonResponse
    {
        app(ImportBatchFeature::class)->assertAvailable($project);
        $batch = $this->withRetryNotice(fn () => app(ImportBatchLookup::class)
            ->handle($request->user(), $project, $id, $organization));

        return response()->json($this->payload($batch));
    }

    private function commit(Request $request, ?Project $project, string $id, ?FinanceScope $organization = null): JsonResponse
    {
        app(ImportBatchFeature::class)->assertAvailable($project);
        app(ImportScopeAccess::class)->authorize($request->user(), $project, $organization);
        $data = $request->validate(['digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/']]);
        $batch = $this->withRetryNotice(fn () => app(CommitImport::class)
            ->handle($request->user(), $project, $id, $data['digest'], $organization));

        return response()->json($this->payload($batch));
    }

    private function withRetryNotice(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (\Throwable $exception) {
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                if (! $cause instanceof QueryException) continue;
                $driver = DB::connection($cause->getConnectionName())->getDriverName();
                $state = (string) ($cause->errorInfo[0] ?? '');
                $code = (int) ($cause->errorInfo[1] ?? 0);
                if (($driver === 'mysql' && in_array($code, [1205, 1213], true))
                    || ($driver === 'sqlite' && in_array($code, [5, 6], true))
                    || ($driver === 'pgsql' && in_array($state, ['40001', '40P01'], true))) {
                    throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(__('lang.scope_change_retry'), $exception);
                }
            }

            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function payload(TransactionImportBatch $batch): array
    {
        $rows = [];
        $fileAvailable = true;
        if (in_array($batch->status, ['ready', 'invalid'], true)) {
            $disk = Storage::disk('local');
            try {
                $fileAvailable = $disk->exists($batch->storage_path) && $disk->size($batch->storage_path) <= $batch->byte_limit;
                $contents = $fileAvailable ? $disk->get($batch->storage_path) : null;
            } catch (FilesystemException $exception) {
                $contents = null;
            }
            $fileAvailable = is_string($contents) && hash_equals($batch->file_digest, hash('sha256', $contents));
            if ($fileAvailable) {
                $rows = app(CsvBatchParser::class)->parse($contents, $batch->project_id ? PreviewImport::PROJECT_HEADERS : PreviewImport::GLOBAL_HEADERS,
                    $batch->row_limit, $batch->byte_limit)['rows'];
            }
        }

        return [
            'id' => $batch->id, 'digest' => $batch->file_digest, 'status' => $batch->status,
            'row_count' => $batch->row_count, 'errors' => $batch->errors, 'transaction_ids' => $batch->transaction_ids,
            'rows' => $rows, 'file_available' => $fileAvailable,
            'expires_at' => $batch->expires_at?->toIso8601String(), 'committed_at' => $batch->committed_at?->toIso8601String(),
        ];
    }
}
