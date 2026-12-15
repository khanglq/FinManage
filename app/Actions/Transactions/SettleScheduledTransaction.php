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
    public function handle(Transaction $schedule, Builder $permittedAccounts, ?int $requestedAccount, ?string $paymentDate = null): Transaction
    {
        Validator::make(['payment_date' => $paymentDate], ['payment_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today']])->validate();
        $connection = $schedule->getConnection();
        return $connection->transaction(function () use ($schedule, $permittedAccounts, $requestedAccount, $paymentDate, $connection) {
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
                $this->requireAvailable($row->status === 'settled' && (int) $row->schedule_paid_account_id === $accountId
                    && ($paymentDate === null || $row->transaction_date?->toDateString() === $paymentDate));
                return $row;
            }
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
                'transaction_date' => $paymentDate ?? now()->toDateString(),
            ])->save();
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
