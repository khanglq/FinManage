<?php

namespace App\Services\Reports;

use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\TransactionCategoryOverride;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class TransactionCategoryOverrideService
{
    public function __construct(
        private readonly ReportingScopeValidator $scopeValidator,
        private readonly ReportingScopeLock $scopeLock,
        private readonly ReportingRevisionLogger $revisions,
    ) {}

    public function setOverride(
        Transaction $transaction,
        FinanceScope $targetScope,
        SubCategory $target,
        User $actor,
        ?string $reason = null,
    ): TransactionCategoryOverride {
        $this->revisions->validateReason($reason);
        return DB::transaction(function () use ($transaction, $targetScope, $target, $actor, $reason): TransactionCategoryOverride {
            $this->scopeLock->acquire($targetScope);
            $transaction = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $this->scopeValidator->assertTransactionCanRollUp($transaction, $targetScope);
            $this->scopeValidator->assertTargetSubCategoryBelongsToScope($target, $targetScope);
            $this->scopeValidator->assertTransactionDirection($transaction, $target);
            $override = TransactionCategoryOverride::query()->where('transaction_id', $transaction->id)
                ->where('target_scope_id', $targetScope->id)->lockForUpdate()->first();
            $before = $override?->getAttributes();
            if ($override) {
                $override->update(['target_sub_category_id' => $target->id, 'created_by_user_id' => $actor->id]);
                $override->refresh();
            } else {
                $override = TransactionCategoryOverride::query()->create([
                    'transaction_id' => $transaction->id, 'target_scope_id' => $targetScope->id,
                    'target_sub_category_id' => $target->id, 'created_by_user_id' => $actor->id,
                ]);
            }
            $this->revisions->record((int) $targetScope->id, 'override', (int) $override->id,
                $before === null ? 'created' : 'updated', $actor, $before, $override->getAttributes(), $reason);
            return $override;
        });
    }

    public function clearOverride(Transaction $transaction, FinanceScope $targetScope, User $actor, ?string $reason = null): void
    {
        $this->revisions->validateReason($reason);
        DB::transaction(function () use ($transaction, $targetScope, $actor, $reason): void {
            $this->scopeLock->acquire($targetScope);
            $transaction = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $this->scopeValidator->assertTransactionCanRollUp($transaction, $targetScope);
            $override = TransactionCategoryOverride::query()->where('transaction_id', $transaction->id)
                ->where('target_scope_id', $targetScope->id)->lockForUpdate()->first();
            if (! $override) return;
            $this->revisions->record((int) $targetScope->id, 'override', (int) $override->id, 'deleted',
                $actor, $override->getAttributes(), null, $reason);
            $override->delete();
        });
    }
}
