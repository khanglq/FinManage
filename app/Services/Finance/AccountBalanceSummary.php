<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

final class AccountBalanceSummary
{
    /** @param Collection<int, array<string, mixed>> $accounts */
    public function total(Collection $accounts): ?array
    {
        if ($accounts->isEmpty() || $accounts->contains(fn (array $row): bool => ! isset($row['current_balance']) || trim((string) ($row['currency'] ?? '')) === '')) {
            return null;
        }
        $currencies = $accounts->map(fn (array $row): string => strtoupper(trim((string) $row['currency'])))->unique();
        if ($currencies->count() !== 1) {
            return null;
        }
        $amount = $accounts->reduce(fn (BigDecimal $sum, array $row): BigDecimal => $sum->plus($row['current_balance']), BigDecimal::zero());
        return ['amount' => (string) $amount->toScale(3), 'currency' => $currencies->first()];
    }
}
