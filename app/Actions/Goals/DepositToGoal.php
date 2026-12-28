<?php

namespace App\Actions\Goals;

use App\Models\Goal;
use App\Models\GoalProgressHistory;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Enums\FinanceScopeType;
use App\Contracts\Auth\PermissionProvider;
use App\Services\Scopes\ScopeWriteFence;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DepositToGoal
{
    public function handle(Goal $goal, User $actor, string $amount, string $date, string $key, mixed $expectedSettingsVersion = null, bool $checkSettingsVersion = false, array $dateResolutions = []): GoalProgressHistory
    {
        Validator::make(['amount' => $amount, 'recorded_on' => $date, 'idempotency_key' => $key], [
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'recorded_on' => ['required', 'date_format:Y-m-d'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ])->validate();
        $goal = Goal::query()->findOrFail($goal->id);
        $actor = $actor->fresh() ?? $actor;
        $this->authorize($goal, $actor);
        $scopeId = (int) $goal->finance_scope_id;

        // The history and goal saves increment the revision; replay must not increment it.
        return app(ScopeWriteFence::class)->run([$scopeId], function () use ($goal, $actor, $amount, $date, $key, $scopeId, $expectedSettingsVersion, $checkSettingsVersion, $dateResolutions): GoalProgressHistory {
            $locked = Goal::query()->lockForUpdate()->findOrFail($goal->id);
            abort_unless((int) $locked->finance_scope_id === $scopeId, 409);
            $actor = $actor->fresh() ?? $actor;
            $this->authorize($locked, $actor);
            $existing = GoalProgressHistory::query()->where('goal_id', $locked->id)->where('idempotency_key', $key)->first();
            if ($existing) return $this->sameIntent($existing, $actor, $amount, $date, $scopeId, $dateResolutions);
            $currency = \App\Models\FinanceScope::query()->whereKey($scopeId)->value('currency_code');
            if ($currency === null) {
                throw ValidationException::withMessages(['currency' => __('lang.scope_currency_unreconciled')]);
            }
            app(\App\Services\Finance\MoneyAmountPrecision::class)->assertAllowed($amount, $currency, 'amount');
            if ($checkSettingsVersion) app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent($scopeId, $expectedSettingsVersion);

            $history = new GoalProgressHistory([
                'goal_id' => $locked->id, 'actor_user_id' => $actor->id,
                'amount' => (string) BigDecimal::of($amount)->toScale(3), 'recorded_on' => $date, 'idempotency_key' => $key,
            ]);
            $history->chooseDateResolutions($dateResolutions)->save();
            $locked->forceFill(['deposit_amount' => (string) BigDecimal::of((string) $locked->deposit_amount)->plus($amount)->toScale(3)])->save();
            return $history;
        }, didWrite: static fn (): bool => false);
    }

    private function sameIntent(GoalProgressHistory $history, User $actor, string $amount, string $date, int $scopeId, array $dateResolutions): GoalProgressHistory
    {
        $anchor = DB::table('scope_time_anchors')->where('scope_id', $scopeId)
            ->where('entity_type', 'goal_progress_history')->where('entity_id', $history->id)
            ->where('field_key', 'recorded_on')->first(['original_local_date', 'origin_zone', 'origin_offset_seconds', 'instant_utc', 'source_kind']);
        $originalDate = $anchor?->original_local_date;
        $requestedDate = is_string($originalDate) ? substr($originalDate, 0, 10) : $history->recorded_on->toDateString();
        $choice = $dateResolutions['recorded_on'] ?? null;
        $matchesChoice = $choice === null ? $anchor?->source_kind !== 'explicit_local' :
            $anchor?->source_kind === 'explicit_local'
            && (int) $choice['offset_seconds'] === (int) $anchor->origin_offset_seconds
            && \Carbon\CarbonImmutable::parse($anchor->instant_utc, 'UTC')->setTimezone($anchor->origin_zone)->format('H:i:s') === $choice['time'];
        if ((int) $history->actor_user_id !== (int) $actor->id
            || ! BigDecimal::of($history->amount)->isEqualTo($amount)
            || $requestedDate !== $date || ! $matchesChoice || count($dateResolutions) > ($choice === null ? 0 : 1)) {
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
