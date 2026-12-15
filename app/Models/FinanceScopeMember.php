<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceScopeMember extends Model
{
    protected $fillable = [
        'finance_scope_id',
        'user_id',
        'status',
        'joined_at',
        'removed_at',
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    public function financeScope(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
