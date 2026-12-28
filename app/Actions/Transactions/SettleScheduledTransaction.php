<?php

namespace App\Actions\Transactions;

use App\Enums\TransactionType;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Validator;

final class SettleScheduledTransaction
{
    /** The schedule itself is the idempotency key. The recorded account identifies the original payment. */
    public function handle(Transaction $schedule, Builder $permittedAccounts, ?int $requestedAccount, ?string $paymentDate = null, mixed $expectedSettingsVersion = null, bool $checkSettingsVersion = false, array $dateResolutions = []): Transaction
    {
        $scope = \App\Models\FinanceScope::query()->findOrFail($schedule->finance_scope_id);
        try {
            $today = app(\App\Services\Scopes\BusinessClock::class)->today($scope->business_timezone);
        } catch (\InvalidArgumentException) {
            abort(409, __('lang.business_timezone_unknown'));
        }
        Validator::make(['payment_date' => $paymentDate], ['payment_date' => ['nullable', 'date_format:Y-m-d']])->validate();
        $connection = $schedule->getConnection();
        $choice = $dateResolutions['payment_date'] ?? null;
        return $connection->transaction(function () use ($schedule, $permittedAccounts, $requestedAccount, $paymentDate, $connection, $today, $expectedSettingsVersion, $checkSettingsVersion, $choice) {
            $query = $schedule->newQuery()->whereKey($schedule->id)
                ->where('project_id', $schedule->project_id)
                ->where('finance_scope_id', $schedule->finance_scope_id)
                ->whereDoesntHave('financeOperationLink');
            if ($connection->getDriverName() === 'sqlite') {
                // SQLite has no row locks. Reserve the writer before reading the decision state.
                (clone $query)->toBase()->update(['id' => $connection->raw('id')]);
            }
            $row = $query->lockForUpdate()->first();
            $this->requireAvailable($row !== null);
            $accountId = $requestedAccount ?? (int) ($row->schedule_paid_account_id ?? $schedule->account_id);
            if ($row->schedule_paid_account_id !== null) {
                $anchor = $connection->table('scope_time_anchors')
                    ->where('scope_id', $row->finance_scope_id)->where('entity_type', 'transaction')
                    ->where('entity_id', $row->id)->where('field_key', 'transaction_date')->first();
                $originalDate = $anchor?->original_local_date;
                $recordedDate = is_string($originalDate) ? substr($originalDate, 0, 10) : $row->transaction_date?->toDateString();
                $this->requireAvailable($row->status === 'settled' && (int) $row->schedule_paid_account_id === $accountId
                    && ($paymentDate === null || $recordedDate === $paymentDate));
                if ($choice !== null) {
                    $localTime = $anchor ? \Carbon\CarbonImmutable::parse($anchor->instant_utc, 'UTC')->setTimezone($anchor->origin_zone)->format('H:i:s') : null;
                    $this->requireAvailable($anchor && $anchor->source_kind === 'explicit_local'
                        && $localTime === $choice['time'] && (int) $anchor->origin_offset_seconds === (int) $choice['offset_seconds']);
                }
                return $row;
            }
            if ($checkSettingsVersion) app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)
                ->assertCurrent((int) $row->finance_scope_id, $expectedSettingsVersion);
            Validator::make(['payment_date' => $paymentDate], ['payment_date' => ['nullable', 'before_or_equal:'.$today]])->validate();
            $type = TransactionType::tryFrom($row->type);
            $this->requireAvailable($type?->isUpcoming() && in_array($row->status, ['upcoming', 'pending'], true));
            $account = $permittedAccounts->whereKey($accountId)->where('is_active', true)->lockForUpdate()->first();
            if (! $account || ! $row->currency_snapshot || strtoupper($account->currency) !== strtoupper($row->currency_snapshot)) {
                throw ValidationException::withMessages(['account_id' => __('lang.transaction_currency_mismatch')]);
            }
            $row->forceFill([
                'schedule_paid_account_id' => $accountId,
                'account_id' => $accountId,
                'type' => $type->settledType()->value,
                'status' => 'settled',
                'transaction_date' => $paymentDate ?? $today,
            ]);
            try {
                $row->chooseDateResolutions($choice === null ? [] : ['transaction_date' => $choice])->save();
            } catch (ValidationException $error) {
                if (isset($error->errors()['transaction_date'])) {
                    throw ValidationException::withMessages(['payment_date' => $error->errors()['transaction_date']]);
                }
                throw $error;
            }
            return $row;
        }, 3);
    }

    private function requireAvailable(bool $available): void
    {
        if (! $available) {
            throw ValidationException::withMessages(['transaction' => __('lang.upcoming_payment_unavailable')]);
        }
    }
}
