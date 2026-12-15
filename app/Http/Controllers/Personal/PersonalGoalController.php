<?php

namespace App\Http\Controllers\Personal;

use App\Actions\Goals\DepositToGoal;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\Concerns\ResolvesPersonalFinanceScope;
use App\Models\Account;
use App\Models\Goal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PersonalGoalController extends Controller
{
    use ResolvesPersonalFinanceScope;

    public function index(Request $request): Response
    {
        $scope = $this->personalScope($request);

        return Inertia::render('Personal/Goals', [
            'scope' => ['id' => $scope->id, 'type' => $scope->type->value],
            'goals' => Goal::query()->forFinanceScope($scope)->with(['account:id,name,currency', 'progressHistory'])->latest()->get(),
            'accounts' => Account::query()->forFinanceScope($scope)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $scope = $this->personalScope($request);
        $data = $this->validatedData($request, $scope->id);

        Goal::create([
            ...$data,
            'created_by_user_id' => $request->user()->id,
            'finance_scope_id' => $scope->id,
            'project_id' => null,
            'deposit_amount' => $data['deposit_amount'] ?? 0,
            'status' => 'active',
        ]);

        return back()->with('success', __('lang.goal_created'));
    }

    public function update(Request $request, Goal $goal): RedirectResponse
    {
        $scope = $this->personalScope($request);

        $goal = $this->personalGoal($request, $goal);
        $goal->update($goal->attributesForEdit($this->validatedData($request, $scope->id)));

        return back()->with('success', __('lang.goal_updated'));
    }

    public function deposit(Request $request, Goal $goal, DepositToGoal $depositToGoal): RedirectResponse
    {
        $goal = $this->personalGoal($request, $goal);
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
        $this->personalGoal($request, $goal)->delete();

        return back()->with('success', __('lang.goal_deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request, int $scopeId): array
    {
        return $request->validate([
            'account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('finance_scope_id', $scopeId)],
            'name' => ['required', 'string', 'max:255'],
            'opening_amount' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
            'target_amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'target_date' => ['nullable', 'date'],
            'status' => ['sometimes', Rule::in(['active', 'completed', 'archived'])],
            'description' => ['nullable', 'string'],
        ]);
    }
}
