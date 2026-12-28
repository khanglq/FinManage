<?php

namespace App\Services\Teams;

use App\Enums\FinanceScopeType;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final class TeamCurrencyGuard
{
    /** Acquire the stable Team lock before any currency or history is read. */
    public function lockTeam(int $teamId): FinanceScope
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Team currency requires an active transaction.');
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('finance_scopes')->where('id', $teamId)->update(['id' => DB::raw('id')]);
        }

        $team = FinanceScope::query()->lockForUpdate()->findOrFail($teamId);
        abort_unless($team->type === FinanceScopeType::Team && $team->status === 'active', 404);

        return $team;
    }

    /** The caller must hold the Team lock until the account write commits. */
    public function assertWritable(FinanceScope $team, ?string $requested, string $errorField = 'currency'): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Team currency requires an active transaction.');
        }

        $currency = strtoupper(trim((string) ($requested ?: $team->currency_code ?: config('finmanage.currency', 'VND'))));
        $this->inspect($team, $currency, $errorField);
        $metadata = $team->metadata ?? [];
        if ($team->currency_code === null && ! array_key_exists('currency', $metadata)) {
            $metadata['currency'] = $currency;
            $team->update(['metadata' => $metadata]);
        }

        return $currency;
    }

    /** @return array{currency: ?string, status: ?string} */
    public function forEmptyTotals(FinanceScope $team): array
    {
        try {
            $currency = $this->inspect($team);
        } catch (ValidationException) {
            return ['currency' => null, 'status' => 'unknown'];
        }

        if ($currency === null) {
            return ['currency' => null, 'status' => 'unset'];
        }
        if (! preg_match('/^[A-Z]{3}$/D', $currency)) {
            return ['currency' => null, 'status' => 'unknown'];
        }

        return ['currency' => $currency, 'status' => null];
    }

    /** Read the canonical currency without changing Team metadata. */
    public function inspect(FinanceScope $team, ?string $requested = null, string $errorField = 'currency'): ?string
    {
        $metadata = $team->metadata ?? [];
        $historical = Account::withTrashed()->where('finance_scope_id', $team->id)->distinct()->pluck('currency')
            ->concat(Transaction::withTrashed()->where('finance_scope_id', $team->id)->distinct()->pluck('currency_snapshot'));

        if ($team->currency_code !== null) {
            $historical->push($team->currency_code);
        }
        if (array_key_exists('currency', $metadata)) {
            $historical->push($metadata['currency']);
        }

        $currencies = $historical->map(fn ($value): string => strtoupper(trim((string) $value)))->unique()->values();
        if ($currencies->contains('')) {
            throw ValidationException::withMessages([$errorField => __('lang.team_currency_history_unknown')]);
        }
        if ($currencies->count() > 1) {
            throw ValidationException::withMessages([$errorField => __('lang.team_currency_history_inconsistent')]);
        }
        $expected = $requested === null ? null : strtoupper(trim($requested));
        if ($expected !== null && $currencies->isNotEmpty() && $currencies->first() !== $expected) {
            throw ValidationException::withMessages([$errorField => __('lang.team_single_currency_only')]);
        }

        return $currencies->first() ?? $expected;
    }
}
