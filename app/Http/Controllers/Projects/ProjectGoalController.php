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
    public function dateResolution(Request $request, Project $project): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i:s'], 'scope_settings_version' => ['required', 'integer', 'min:0']]);
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $project, $data) {
            [$project, $scope] = app(\App\Services\Projects\ProjectScopeWriteLock::class)->acquire($project, false);
            app(\App\Services\Projects\ProjectMemberAccessGuard::class)->assertActiveScope($scope);
            $active = \App\Models\FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $request->user()->id)->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($active && app(\App\Services\Projects\ProjectAccessService::class)->canAccess($request->user(), $project)
                && app(\App\Contracts\Auth\PermissionProvider::class)->canInScope($request->user(), $scope, 'goals.view')
                && app(\App\Infrastructure\Auth\ScopedPermissionReadLock::class)->allows($request->user(), $scope, 'goals.view'), 403);
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $scope->id, $data['scope_settings_version']);
            try {
                $zone = (string) $scope->business_timezone;
                $midnights = \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, '00:00:00');
                if (count($midnights) > 1 && $data['time'] !== '00:00:00') {
                    throw ValidationException::withMessages(['time' => __('lang.scope_date_choice_repeated_time')]);
                }
                return response()->json(['timezone' => $zone,
                    'date_exists' => \App\Services\Scopes\LocalDateAnchor::dateHasInstants($data['date'], $zone),
                    'midnight_candidates' => $midnights,
                    'candidates' => \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, $data['time'])]);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['date' => __('lang.business_timezone_unknown')]);
            }
        }, 3);
    }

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
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $project): RedirectResponse {
            [$project] = app(\App\Services\Projects\ProjectScopeWriteLock::class)->acquire($project, false);
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $project->finance_scope_id, $request->input('scope_settings_version'));
            $data = $this->validatedData($request);
            $account = $this->accountForProject($request, $project, $data['account_id'] ?? null);

            $goal = new Goal([
                ...$data,
                'created_by_user_id' => $request->user()->id,
                'project_id' => $project->id,
                'finance_scope_id' => $project->finance_scope_id,
                'account_id' => $account?->id,
                'deposit_amount' => $data['deposit_amount'] ?? 0,
                'status' => 'active',
            ]);
            $goal->chooseDateResolutions($data['date_resolutions'] ?? [])->save();

            return back()->with('success', __('lang.goal_created'));
        }, attempts: 3);
    }

    public function update(Request $request, Project $project, Goal $goal): RedirectResponse
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $project, $goal): RedirectResponse {
            [$project] = app(\App\Services\Projects\ProjectScopeWriteLock::class)->acquire($project, false);
            $goal = Goal::query()->where('finance_scope_id', $project->finance_scope_id)->lockForUpdate()->findOrFail($goal->id);
            $this->authorizeProjectGoal($project, $goal);
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $project->finance_scope_id, $request->input('scope_settings_version'));

            $data = $goal->attributesForEdit($this->validatedData($request));
            $account = $this->accountForProject($request, $project, $data['account_id'] ?? null, $goal);

            $goal->chooseDateResolutions($data['date_resolutions'] ?? [])->update([
                ...$data,
                'account_id' => $account?->id,
            ]);

            return back()->with('success', __('lang.goal_updated'));
        }, attempts: 3);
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
            'date_resolutions' => ['sometimes', 'array:recorded_on'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
        ]);

        $history = $depositToGoal->handle($goal, $request->user(), (string) $data['amount'], $data['recorded_on'], $data['idempotency_key'],
            $request->input('scope_settings_version'), true, $data['date_resolutions'] ?? []);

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
            'date_resolutions' => ['sometimes', 'array:target_date'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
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
