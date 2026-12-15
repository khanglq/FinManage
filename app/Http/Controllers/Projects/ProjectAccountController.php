<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Accounts\DeleteAccount;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProjectAccountController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        $accounts = $this->accountsForProject($request, $project);
        return Inertia::render('Projects/Accounts', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'status' => $project->status,
            ],
            'accounts' => $accounts,
            'balance_total' => app(\App\Services\Finance\AccountBalanceSummary::class)->total(collect($accounts)),
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        Account::create([
            ...$this->validatedData($request),
            'created_by_user_id' => $request->user()->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);

        return back()->with('success', __('lang.account_created'));
    }

    public function update(Request $request, Project $project, Account $account): RedirectResponse
    {
        $this->authorizeProjectOwnedAccount($project, $account);

        $account->update($this->validatedData($request));

        return back()->with('success', __('lang.account_updated'));
    }

    public function destroy(Project $project, Account $account, DeleteAccount $deleteAccount): RedirectResponse
    {
        $this->authorizeProjectOwnedAccount($project, $account);

        $deleteAccount->handle($account);

        return back()->with('success', __('lang.account_deleted'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function accountsForProject(Request $request, Project $project): array
    {
        $projectAccounts = Account::query()->forProject($project)
            ->forFinanceScope($project->finance_scope_id)->orderBy('name')->get();

        return $projectAccounts
            ->map(fn (Account $account): array => $this->serializeAccount($request, $project, $account))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAccount(Request $request, Project $project, Account $account): array
    {
        $isProjectOwned = (int) $account->project_id === (int) $project->id;

        return [
            'id' => $account->id,
            'name' => $account->name,
            'account_number' => $account->account_number,
            ...$account->projectReportAmountsFor($request->user(), $project),
            'transactions_count' => $account->projectTransactionsCountFor($request->user(), $project),
            'description' => $account->description,
            'type' => $account->type,
            'currency' => $account->currency,
            'is_active' => $account->is_active,
            'scope' => $isProjectOwned ? 'project' : 'global',
            'project_id' => $account->project_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'account_number' => ['nullable', 'string', 'max:255'],
            'opening_balance' => ['required', 'numeric', 'decimal:0,3'],
            'description' => ['nullable', 'string'],
            'type' => ['nullable', 'string', 'max:255'],
            'currency' => ['nullable', 'string', 'size:3'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function authorizeProjectOwnedAccount(Project $project, Account $account): void
    {
        abort_unless((int) $account->project_id === (int) $project->id
            && (int) $account->finance_scope_id === (int) $project->finance_scope_id, 404);
    }
}
