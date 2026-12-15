<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeamSettlementPayment extends Model
{
    public const STATUS_PENDING_CONFIRMATION = 'pending_confirmation';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'settlement_id',
        'finance_operation_id',
        'finance_scope_id',
        'member_user_id',
        'amount',
        'team_payment_transaction_id',
        'personal_transaction_id',
        'status',
        'initiated_by_user_id',
        'confirmed_by_user_id',
        'confirmed_at',
        'rejected_by_user_id',
        'rejected_at',
        'rejection_reason',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:3',
            'confirmed_at' => 'datetime',
            'rejected_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(TeamMemberSettlement::class, 'settlement_id');
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(FinanceOperation::class, 'finance_operation_id');
    }

    public function financeScope(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_user_id');
    }

    public function teamTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'team_payment_transaction_id');
    }

    public function personalTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'personal_transaction_id');
    }

    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by_user_id');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by_user_id');
    }
}
