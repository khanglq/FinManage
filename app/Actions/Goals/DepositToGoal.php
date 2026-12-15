<?php

namespace App\Actions\Goals;

use App\Models\Goal;
use App\Models\GoalProgressHistory;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Enums\FinanceScopeType;
use App\Contracts\Auth\PermissionProvider;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DepositToGoal
{
    public function handle(Goal $goal, User $actor, string $amount, string $date, string $key): GoalProgressHistory
    {
        Validator::make(['amount' => $amount, 'recorded_on' => $date, 'idempotency_key' => $key], [
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'recorded_on' => ['required', 'date_format:Y-m-d'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ])->validate();
        $goal = Goal::query()->findOrFail($goal->id);
        $actor = $actor->fresh() ?? $actor;
        $this->authorize($goal, $actor);
        $existing = GoalProgressHistory::query()->where('goal_id', $goal->id)->where('idempotency_key', $key)->first();
        if ($existing) return $this->sameIntent($existing, $actor, $amount, $date);

        return DB::transaction(function () use ($goal, $actor, $amount, $date, $key): GoalProgressHistory {
            if (DB::getDriverName() === 'sqlite') {
                DB::table('goals')->where('id', $goal->id)->update(['id' => DB::raw('id')]);
            }
            $locked = Goal::query()->lockForUpdate()->findOrFail($goal->id);
            $this->authorize($locked, $actor);
            $existing = GoalProgressHistory::query()->where('goal_id', $locked->id)->where('idempotency_key', $key)->first();
            if ($existing) return $this->sameIntent($existing, $actor, $amount, $date);

            $history = GoalProgressHistory::create([
                'goal_id' => $locked->id, 'actor_user_id' => $actor->id,
                'amount' => (string) BigDecimal::of($amount)->toScale(3), 'recorded_on' => $date, 'idempotency_key' => $key,
            ]);
            $locked->forceFill(['deposit_amount' => (string) BigDecimal::of((string) $locked->deposit_amount)->plus($amount)->toScale(3)])->save();
            return $history;
        });
    }

    private function sameIntent(GoalProgressHistory $history, User $actor, string $amount, string $date): GoalProgressHistory
    {
        if ((int) $history->actor_user_id !== (int) $actor->id
            || ! BigDecimal::of($history->amount)->isEqualTo($amount)
            || $history->recorded_on->toDateString() !== $date) {
            throw ValidationException::withMessages(['idempotency_key' => __('lang.goal_progress_conflict')]);
        }
        return $history;
    }

    private function authorize(Goal $goal, User $actor): void
    {
        $scope = $goal->financeScope;
        abort_unless($scope !== null, 404);
        if ($scope->type === FinanceScopeType::Personal) {
            abort_unless((int) $scope->owner_user_id === (int) $actor->id, 404);
            return;
        }
        $permissions = app(PermissionProvider::class);
        $member = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
            ->where('user_id', $actor->id)->where('status', 'active')->exists();
        abort_unless($member && $permissions->canInScope($actor, $scope, 'goals.deposit'), 403);
    }
}
