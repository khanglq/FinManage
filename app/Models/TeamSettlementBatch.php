<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TeamSettlementBatch extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_SETTLING = 'settling';

    public const STATUS_SETTLED = 'settled';

    protected $fillable = [
        'finance_scope_id',
        'period_start',
        'period_end',
        'currency',
        'status',
        'closed_by_user_id',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'closed_at' => 'datetime',
        ];
    }

    public function financeScope(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    public function memberSettlements(): HasMany
    {
        return $this->hasMany(TeamMemberSettlement::class, 'batch_id');
    }
}
