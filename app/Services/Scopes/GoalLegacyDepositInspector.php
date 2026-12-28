<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Checks the portion of a goal deposit that predates its recorded history. */
final class GoalLegacyDepositInspector
{
    public function inspect(FinanceScope $scope, array $proofs, bool $current = false): array
    {
        if ($current && DB::transactionLevel() < 1) throw new \LogicException('Current goal inspection requires a transaction.');
        $entries = [];
        $exceptions = [];
        $goals = DB::table('goals')->where('finance_scope_id', $scope->id)->orderBy('id')
            ->when($current, fn ($query) => $query->lockForUpdate())->get();
        foreach ($goals as $goal) {
            $sum = BigDecimal::zero();
            foreach (DB::table('goal_progress_history')->where('goal_id', $goal->id)->orderBy('id')
                ->when($current, fn ($query) => $query->lockForUpdate())->pluck('amount') as $amount) {
                $sum = $sum->plus((string) $amount);
            }
            $legacy = BigDecimal::of((string) $goal->deposit_amount)->minus($sum);
            $proof = null;
            if ($legacy->isNegative()) {
                $exceptions[] = 'goal_deposit_history_inconsistent';
            } elseif (! $legacy->isZero()) {
                $matching = collect($proofs)->filter(fn ($item) => is_array($item) && (int) ($item['goal_id'] ?? 0) === (int) $goal->id)->values();
                $candidate = $matching->count() === 1 ? $matching[0] : [];
                $source = is_string($candidate['source'] ?? null) ? realpath($candidate['source']) : false;
                $checksum = $candidate['source_sha256'] ?? null;
                $valid = ($candidate['currency'] ?? null) === $scope->currency_code
                    && is_numeric($candidate['legacy_amount'] ?? null)
                    && BigDecimal::of((string) $candidate['legacy_amount'])->isEqualTo($legacy)
                    && $source && is_file($source) && is_string($checksum)
                    && preg_match('/^[a-f0-9]{64}$/D', $checksum) && hash_equals($checksum, hash_file('sha256', $source));
                if (! $valid) $exceptions[] = 'goal_legacy_deposit_unverified';
                else $proof = $candidate;
            }
            $entries[] = ['goal_id' => (int) $goal->id, 'legacy_amount' => (string) $legacy->toScale(3), 'proof' => $proof];
        }

        return ['entries' => $entries, 'exceptions' => array_values(array_unique($exceptions))];
    }
}
