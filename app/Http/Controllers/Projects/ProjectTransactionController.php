<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Transactions\SettleScheduledTransaction;
use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\StoreProjectTransactionRequest;
use App\Http\Requests\Projects\UpdateProjectTransactionRequest;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Transaction;
use App\Modules\Cashbook\Application\RecordTransaction;
use App\Queries\ProjectTransactionQuery;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\OperationLegGuard;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Import\ImportBatchFeature;
use App\Services\Projects\ProjectAccessService;
use App\Services\Projects\ProjectMemberAccessGuard;
use App\Services\TransactionReceiptService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectTransactionController extends Controller
{
    public function __construct(private readonly CategoryScopeService $categoryScopeService) {}

    public function index(Request $request, Project $project, ProjectTransactionQuery $query): Response
    {
        $this->authorizeActiveProjectMember($request, $project);
        $context = FinanceContext::project($project);
        $allowedSubCategories = $this->categoryScopeService->allowedSubCategories($request->user(), $context);
        $projectCategories = $allowedSubCategories
            ->filter(fn (array $subCategory): bool => (int) $subCategory['project_id'] === (int) $project->id);
        $ancestorIds = $projectCategories->flatMap(fn (array $subCategory) => collect(explode('/', trim((string) $subCategory['path'], '/')))
            ->filter()->map(fn ($id) => (int) $id)->reject(fn (int $id) => $id === (int) $subCategory['id']))->unique()->values();
        $inactiveAncestors = \App\Models\SubCategory::withTrashed()->whereIn('id', $ancestorIds)
            ->where(fn (Builder $query) => $query->where('is_active', false)->orWhereNotNull('deleted_at'))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $assignableProjectIds = \App\Models\SubCategory::query()->whereIn('id', $projectCategories->pluck('id'))
            ->where('finance_scope_id', $project->finance_scope_id)->where('is_active', true)
            ->whereDoesntHave('children')
            ->whereHas('category', fn (Builder $query) => $query->where('finance_scope_id', $project->finance_scope_id)
                ->where('is_active', true)->whereNull('deleted_at'))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        return Inertia::render('Projects/Transactions', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'status' => $project->status,
            ],
            ...$query->handle($request->user(), $project, $request->only(['type', 'account_id', 'search'])),
            'filters' => $request->only(['type', 'account_id', 'search']),
            'accounts' => $this->accountOptions($request, $project),
            'requires_project_category' => true,
            'batch_import_enabled' => app(ImportBatchFeature::class)->enabled($project),
            'project_sub_categories' => $projectCategories
                ->filter(fn (array $subCategory): bool => in_array((int) $subCategory['id'], $assignableProjectIds, true)
                    && collect(explode('/', trim((string) $subCategory['path'], '/')))
                        ->filter()->map(fn ($id) => (int) $id)->intersect($inactiveAncestors)->isEmpty())
                ->values(),
        ]);
    }

    public function store(StoreProjectTransactionRequest $request, Project $project): RedirectResponse
    {
        app(RecordTransaction::class)->handleProject($request->user(), $project, $request->validated());

        return back()->with('success', __('lang.transaction_created'));
    }

    public function update(
        UpdateProjectTransactionRequest $request,
        Project $project,
        Transaction $transaction,
    ): RedirectResponse {
        $this->authorizeProjectTransaction($request, $project, $transaction);

        app(OperationLegGuard::class)->assertOrdinaryTransaction($transaction);

        app(RecordTransaction::class)->handleProject($request->user(), $project, $request->validated(), $transaction);

        return back()->with('success', __('lang.transaction_updated'));
    }

    public function destroy(Request $request, Project $project, Transaction $transaction): RedirectResponse
    {
        app(RecordTransaction::class)->voidProjectTransaction($request->user(), $project, $transaction);

        return back()->with('success', __('lang.transaction_deleted'));
    }

    public function pay(Request $request, Project $project, Transaction $transaction): RedirectResponse
    {
        $this->authorizeProjectTransaction($request, $project, $transaction);
        $data = $request->validate(['account_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'payment_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:today']]);
        DB::transaction(function () use ($request, $project, $transaction, $data): void {
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($project->finance_scope_id);
            app(ProjectMemberAccessGuard::class)->assertActiveScope($scope);
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($request->user(), (int) $scope->id, 'transaction');
            $active = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $request->user()->id)->where('status', 'active')->exists();
            abort_unless($active && app(ProjectAccessService::class)->canAccess($request->user(), $project)
                && app(PermissionProvider::class)->canInScope($request->user(), $scope, 'transactions.pay')
                && app(ScopedPermissionReadLock::class)->allows($request->user(), $scope, 'transactions.pay'), 403);
            $transaction = Transaction::query()->where('project_id', $project->id)
                ->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($transaction->id);
            $accountId = (int) ($data['account_id'] ?? $transaction->schedule_paid_account_id ?? $transaction->account_id);
            $leaves = array_map('intval', array_values(array_filter([
                $transaction->sub_category_id,
            ])));
            $guard->lockMasters([$accountId], $leaves, $grants);
            $this->authorizeProjectTransaction($request, $project, $transaction);
            $accounts = Account::query()->where('project_id', $project->id)->where('finance_scope_id', $scope->id);
            app(SettleScheduledTransaction::class)->handle($transaction, $accounts, $data['account_id'] ?? null, $data['payment_date'] ?? null);
        });

        return back()->with('success', __('lang.transaction_paid'));
    }

    public function export(Request $request, Project $project): StreamedResponse
    {
        $this->authorizeActiveProjectMember($request, $project);
        $query = $this->scopedProjectTransactions($request, $project)
            ->withTrashed()
            ->with(['account', 'subCategory.category', 'project'])
            ->orderBy('id');

        foreach (['type', 'account_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->input($filter));
            }
        }

        if ($request->filled('search')) {
            $search = '%'.trim((string) $request->string('search')).'%';
            $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', $search)
                    ->orWhere('reference', 'like', $search)
                    ->orWhere('description', 'like', $search);
            });
        }

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'wb');

            if ($output === false) {
                return;
            }

            fputcsv($output, [
                'project_code',
                'project_name',
                'transaction_date',
                'name',
                'account',
                'project_category',
                'project_sub_category',
                'type',
                'amount',
                'due_date',
                'reference',
                'description',
                'id',
                'currency',
                'status',
                'is_voided',
            ]);

            $query->chunkById(500, function ($transactions) use ($output): void {
                foreach ($transactions as $transaction) {
                    fputcsv($output, [
                        $transaction->project?->code,
                        $transaction->project?->name,
                        $transaction->transaction_date?->toDateString(),
                        $transaction->name,
                        $transaction->account?->name,
                        $transaction->subCategory?->category?->name,
                        $transaction->subCategory?->name,
                        $transaction->type,
                        $transaction->amount,
                        $transaction->due_date?->toDateString(),
                        $transaction->reference,
                        $transaction->description,
                        $transaction->id,
                        app(TransactionCurrencyReader::class)->historical($transaction),
                        $transaction->status,
                        $transaction->trashed() ? '1' : '0',
                    ]);
                }
            });

            fclose($output);
        }, 'finmanage-project-'.$project->code.'-transactions.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function importTemplate(Project $project): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $output = fopen('php://output', 'wb');

            if ($output === false) {
                return;
            }

            fputcsv($output, [
                'account_id',
                'sub_category_id',
                'type',
                'name',
                'amount',
                'transaction_date',
                'due_date',
                'reference',
                'description',
            ]);
            fputcsv($output, [
                '1',
                '1',
                'expense',
                'Sample project expense',
                '100000.000',
                now()->toDateString(),
                '',
                'PROJECT-SAMPLE-001',
                'Template row',
            ]);
            fclose($output);
        }, 'finmanage-project-'.$project->code.'-transactions-template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function receipt(Request $request, Project $project, Transaction $transaction): BinaryFileResponse
    {
        $this->authorizeActiveProjectMember($request, $project);
        $this->authorizeProjectTransaction($request, $project, $transaction);
        abort_unless($transaction->receipt_path, 404);

        $path = app(TransactionReceiptService::class)->resolvePath($transaction->receipt_path, $transaction);
        abort_unless($path !== null, 404);

        return response()->file($path, [
            'Content-Type' => $transaction->receipt_mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.$transaction->receipt_original_name.'"',
        ]);
    }

    public function destroyReceipt(
        Request $request,
        Project $project,
        Transaction $transaction,
    ): RedirectResponse {
        app(RecordTransaction::class)->detachProjectReceipt($request->user(), $project, $transaction);

        return back()->with('success', __('lang.receipt_deleted'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function accountOptions(Request $request, Project $project): array
    {
        return Account::query()
            ->forProject($project)
            ->where('finance_scope_id', $project->finance_scope_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'project_id', 'currency'])
            ->map(fn (Account $account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'currency' => $account->currency,
                'project_id' => $account->project_id,
            ])
            ->values()
            ->all();
    }

    private function authorizeProjectTransaction(Request $request, Project $project, Transaction $transaction): void
    {
        abort_unless((int) $transaction->project_id === (int) $project->id, 404);

        $this->categoryScopeService->authorizeTransaction($request->user(), $transaction, FinanceContext::project($project));
    }

    private function authorizeActiveProjectMember(Request $request, Project $project): void
    {
        abort_unless(FinanceScopeMember::query()->where('finance_scope_id', $project->finance_scope_id)
            ->where('user_id', $request->user()->id)->where('status', 'active')->exists(), 404);
    }

    private function scopedProjectTransactions(Request $request, Project $project): Builder
    {
        $allowedSubCategoryIds = $this->categoryScopeService
            ->includingArchived()->forUser($request->user(), FinanceContext::project($project))
            ->allowedSubCategoryIds();

        $query = Transaction::query()->forProject($project);

        if ($allowedSubCategoryIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('sub_category_id', $allowedSubCategoryIds);
    }
}
