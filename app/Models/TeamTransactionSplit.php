<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeamTransactionSplit extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_INCLUDED = 'included';

    public const STATUS_WAIVED = 'waived';

    public const STATUS_VOIDED = 'voided';

    public const STATUS_SUPERSEDED = 'superseded';

    protected $fillable = [
        'transaction_id',
        'finance_scope_id',
        'member_user_id',
        'team_member_settlement_id',
        'amount',
        'status',
        'note',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:3',
            'currency_generation' => 'integer',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function financeScope(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_user_id');
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(TeamMemberSettlement::class, 'team_member_settlement_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
