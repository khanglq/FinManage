<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Goals\DepositToGoal;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Goal;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProjectGoalController extends Controller
{
    public function index(Request $request, Project $project): Response
    {
        return Inertia::render('Projects/Goals', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'status' => $project->status,
            ],
            'goals' => Goal::query()
                ->forProject($project)
                ->with(['account:id,name,currency', 'progressHistory'])
                ->latest()
                ->get(),
            'accounts' => $this->accountOptions($request, $project),
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $data = $this->validatedData($request);
        $account = $this->accountForProject($request, $project, $data['account_id'] ?? null);

        Goal::create([
            ...$data,
            'created_by_user_id' => $request->user()->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account?->id,
            'deposit_amount' => $data['deposit_amount'] ?? 0,
            'status' => 'active',
        ]);

        return back()->with('success', __('lang.goal_created'));
    }

    public function update(Request $request, Project $project, Goal $goal): RedirectResponse
    {
        $this->authorizeProjectGoal($project, $goal);

        $data = $goal->attributesForEdit($this->validatedData($request));
        $account = $this->accountForProject($request, $project, $data['account_id'] ?? null, $goal);

        $goal->update([
            ...$data,
            'account_id' => $account?->id,
        ]);

        return back()->with('success', __('lang.goal_updated'));
    }

    public function deposit(
        Request $request,
        Project $project,
        Goal $goal,
        DepositToGoal $depositToGoal,
    ): RedirectResponse {
        $this->authorizeProjectGoal($project, $goal);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'recorded_on' => ['required', 'date_format:Y-m-d'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ]);

        $history = $depositToGoal->handle($goal, $request->user(), (string) $data['amount'], $data['recorded_on'], $data['idempotency_key']);

        return back()->with('success', __('lang.goal_deposit_added'))->with('goal_progress_id', $history->id);
    }

    public function destroy(Project $project, Goal $goal): RedirectResponse
    {
        $this->authorizeProjectGoal($project, $goal);

        $goal->delete();

        return back()->with('success', __('lang.goal_deleted'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function accountOptions(Request $request, Project $project): array
    {
        $projectAccounts = Account::query()
            ->forProject($project)
            ->forFinanceScope($project->finance_scope_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'project_id']);

        return $projectAccounts
            ->map(fn (Account $account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'project_id' => $account->project_id,
                'scope' => $account->project_id === null ? 'global' : 'project',
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request): array
    {
        return $request->validate([
            'account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'name' => ['required', 'string', 'max:255'],
            'opening_amount' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
            'target_amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'target_date' => ['nullable', 'date'],
            'status' => ['sometimes', Rule::in(['active', 'completed', 'archived'])],
            'description' => ['nullable', 'string'],
        ]);
    }

    private function accountForProject(Request $request, Project $project, mixed $accountId, ?Goal $goal = null): ?Account
    {
        if ($accountId === null || $accountId === '') {
            return null;
        }

        $unchanged = $goal && (int) $goal->account_id === (int) $accountId;
        $account = Account::withTrashed()->whereKey((int) $accountId)->first();
        if (! $account || (! $unchanged && ($account->trashed() || ! $account->is_active))) {
            throw ValidationException::withMessages(['account_id' => __('validation.exists', ['attribute' => 'account_id'])]);
        }

        if ((int) $account->project_id === (int) $project->id
            && (int) $account->finance_scope_id === (int) $project->finance_scope_id) {
            return $account;
        }

        throw ValidationException::withMessages([
            'account_id' => __('validation.exists', ['attribute' => 'account_id']),
        ]);
    }

    private function authorizeProjectGoal(Project $project, Goal $goal): void
    {
        abort_unless((int) $goal->project_id === (int) $project->id, 404);
    }
}
