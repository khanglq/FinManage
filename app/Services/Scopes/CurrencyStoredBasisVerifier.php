<?php

namespace App\Services\Scopes;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Checks monetary basis rows against the exact amounts before their transaction can publish. */
final class CurrencyStoredBasisVerifier
{
    public function insert(string $table, array $data): int
    {
        $fields = match ($table) {
            'team_split_currency_bases', 'team_settlement_currency_allocations', 'team_settlement_manual_rates' => ['team_amount', 'personal_amount'],
            'team_settlement_currency_bases' => ['team_remaining', 'personal_remaining'],
            default => throw new LogicException('Unsupported monetary basis table.'),
        };
        if (DB::transactionLevel() < 1) throw new LogicException('A basis write requires a transaction.');
        $id = (int) DB::table($table)->insertGetId($data);
        $stored = DB::table($table)->where('id', $id)->lockForUpdate()->first($fields);
        if (! $stored) throw new LogicException('The inserted basis row is missing.');
        foreach ($fields as $field) {
            $expected = $data[$field] ?? null;
            $actual = $stored?->$field;
            if (($expected === null) !== ($actual === null)
                || ($expected !== null && ! BigDecimal::of((string) $actual)->isEqualTo((string) $expected))) {
                throw ValidationException::withMessages(['amount' => __('lang.scope_currency_storage_precision')]);
            }
        }

        return $id;
    }
}
