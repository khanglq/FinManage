<?php

namespace App\Http\Controllers;

use App\Actions\Goals\DepositToGoal;
use App\Models\Account;
use App\Models\Goal;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class GoalController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Goals/Index', [
            'goals' => Goal::query()->global()->with(['account:id,name,currency', 'progressHistory'])->latest()->get(),
            'accounts' => Account::query()->global()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);

        Goal::create([
            ...$data,
            'created_by_user_id' => $request->user()->id,
            'finance_scope_id' => app(DefaultOrganizationScopeService::class)->id(),
            'deposit_amount' => $data['deposit_amount'] ?? 0,
            'status' => 'active',
        ]);

        return back()->with('success', __('lang.goal_created'));
    }

    public function update(Request $request, Goal $goal): RedirectResponse
    {
        $this->authorizeGlobalGoal($goal);

        $goal->update($goal->attributesForEdit($this->validatedData($request)));

        return back()->with('success', __('lang.goal_updated'));
    }

    public function deposit(Request $request, Goal $goal, DepositToGoal $depositToGoal): RedirectResponse
    {
        $this->authorizeGlobalGoal($goal);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'recorded_on' => ['required', 'date_format:Y-m-d'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ]);

        $history = $depositToGoal->handle($goal, $request->user(), (string) $data['amount'], $data['recorded_on'], $data['idempotency_key']);

        return back()->with('success', __('lang.goal_deposit_added'))->with('goal_progress_id', $history->id);
    }

    public function destroy(Request $request, Goal $goal): RedirectResponse
    {
        $this->authorizeGlobalGoal($goal);

        $goal->delete();

        return back()->with('success', __('lang.goal_deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request): array
    {
        return $request->validate([
            'account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('finance_scope_id', app(DefaultOrganizationScopeService::class)->id())],
            'name' => ['required', 'string', 'max:255'],
            'opening_amount' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
            'target_amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'target_date' => ['nullable', 'date'],
            'status' => ['sometimes', Rule::in(['active', 'completed', 'archived'])],
            'description' => ['nullable', 'string'],
        ]);
    }

    private function authorizeGlobalGoal(Goal $goal): void
    {
        abort_unless(Goal::query()->global()->whereKey($goal->getKey())->exists(), 404);
    }
}
