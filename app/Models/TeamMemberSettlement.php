<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TeamMemberSettlement extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_PENDING_CONFIRMATION = 'pending_confirmation';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_PAID = 'paid';

    public const STATUS_OVERDUE = 'overdue';

    protected $fillable = [
        'batch_id',
        'finance_scope_id',
        'member_user_id',
        'amount_due',
        'amount_paid',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'amount_due' => 'decimal:3',
            'amount_paid' => 'decimal:3',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(TeamSettlementBatch::class, 'batch_id');
    }

    public function financeScope(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_user_id');
    }

    public function splits(): HasMany
    {
        return $this->hasMany(TeamTransactionSplit::class, 'team_member_settlement_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(TeamSettlementPayment::class, 'settlement_id');
    }
}
