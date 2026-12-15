<?php

namespace App\Http\Controllers\Organizations;

use App\Actions\Goals\DepositToGoal;
use App\Contracts\Auth\PermissionProvider;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Goal;
use App\Services\Organizations\OrganizationMemberAccessGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class OrganizationGoalController extends Controller
{
    public function index(Request $request, FinanceScope $organization): Response
    {
        $member = FinanceScopeMember::where('finance_scope_id', $organization->id)->where('user_id', $request->user()->id)->where('status', 'active')->exists();
        abort_unless($request->user()->status === 'active' && $member
            && app(PermissionProvider::class)->canInScope($request->user(), $organization, 'goals.view'), 403);

        $goals = Goal::query()->where('finance_scope_id', $organization->id)->whereNull('project_id')
            ->with(['account:id,name,currency', 'progressHistory'])->latest()->get();
        $referencedAccounts = $goals->pluck('account_id')->filter()->unique()->all();
        $accounts = Account::withTrashed()->where('finance_scope_id', $organization->id)->whereNull('project_id')
            ->where(fn ($query) => $query->where(fn ($active) => $active->where('is_active', true)->whereNull('deleted_at'))
                ->orWhereIn('id', $referencedAccounts))->orderBy('name')->get(['id', 'name', 'is_active', 'deleted_at'])
            ->map(fn (Account $account): array => ['id' => $account->id, 'name' => $account->name,
                'assignable' => $account->is_active && ! $account->trashed()]);

        return Inertia::render('Goals/Index', [
            'goals' => $goals,
            'accounts' => $accounts,
            'goalBasePath' => '/organizations/'.rawurlencode($organization->code).'/goals',
        ]);
    }

    public function store(Request $request, FinanceScope $organization): RedirectResponse
    {
        $this->write($request, $organization, 'goals.create', function (FinanceScope $scope) use ($request): void {
            $data = $this->validatedData($request, $scope);
            $this->validateAccount($scope, $data['account_id'] ?? null);
            Goal::create([...$data, 'created_by_user_id' => $request->user()->id, 'finance_scope_id' => $scope->id,
                'project_id' => null, 'deposit_amount' => $data['deposit_amount'] ?? 0, 'status' => 'active']);
        });
        return back()->with('success', __('lang.goal_created'));
    }

    public function update(Request $request, FinanceScope $organization, Goal $goal): RedirectResponse
    {
        $this->write($request, $organization, 'goals.update', function (FinanceScope $scope) use ($request, $goal): void {
            $goal = $this->lockedGoal($scope, $goal);
            $data = $this->validatedData($request, $scope);
            $this->validateAccount($scope, $data['account_id'] ?? null, $goal);
            $goal->update($goal->attributesForEdit($data));
        });
        return back()->with('success', __('lang.goal_updated'));
    }

    public function deposit(Request $request, FinanceScope $organization, Goal $goal, DepositToGoal $deposit): RedirectResponse
    {
        $history = $this->write($request, $organization, 'goals.deposit', function (FinanceScope $scope) use ($request, $goal, $deposit) {
            $goal = $this->lockedGoal($scope, $goal);
            $data = $request->validate(['amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
                'recorded_on' => ['required', 'date_format:Y-m-d'], 'idempotency_key' => ['required', 'string', 'max:100']]);
            return $deposit->handle($goal, $request->user(), (string) $data['amount'], $data['recorded_on'], $data['idempotency_key']);
        });
        return back()->with('success', __('lang.goal_deposit_added'))->with('goal_progress_id', $history->id);
    }

    public function destroy(Request $request, FinanceScope $organization, Goal $goal): RedirectResponse
    {
        $this->write($request, $organization, 'goals.delete', fn (FinanceScope $scope) => $this->lockedGoal($scope, $goal)->delete());
        return back()->with('success', __('lang.goal_deleted'));
    }

    private function write(Request $request, FinanceScope $organization, string $permission, callable $callback): mixed
    {
        return DB::transaction(function () use ($request, $organization, $permission, $callback) {
            if (DB::getDriverName() === 'sqlite') DB::table('finance_scopes')->where('id', $organization->id)->update(['id' => DB::raw('id')]);
            $scope = app(OrganizationMemberAccessGuard::class)->lock($request->user(), $organization, $permission);
            return $callback($scope);
        });
    }

    private function lockedGoal(FinanceScope $scope, Goal $goal): Goal
    {
        return Goal::query()->where('finance_scope_id', $scope->id)->whereNull('project_id')->lockForUpdate()->findOrFail($goal->id);
    }

    private function validatedData(Request $request, FinanceScope $scope): array
    {
        return $request->validate(['account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('finance_scope_id', $scope->id)],
            'name' => ['required', 'string', 'max:255'], 'opening_amount' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
            'target_amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'], 'deposit_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'target_date' => ['nullable', 'date'], 'status' => ['sometimes', Rule::in(['active', 'completed', 'archived'])],
            'description' => ['nullable', 'string']]);
    }

    private function validateAccount(FinanceScope $scope, mixed $id, ?Goal $goal = null): void
    {
        if (!$id) return;
        $account = Account::withTrashed()->where('finance_scope_id', $scope->id)->whereNull('project_id')->lockForUpdate()->find($id);
        $unchanged = $goal && (int) $goal->account_id === (int) $id;
        if (!$account || (!$unchanged && ($account->trashed() || !$account->is_active))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['account_id' => __('validation.exists', ['attribute' => 'account_id'])]);
        }
    }
}
