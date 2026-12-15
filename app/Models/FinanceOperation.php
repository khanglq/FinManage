<?php

namespace App\Models;

use App\Enums\FinanceOperationStatus;
use App\Enums\FinanceOperationTransactionRole;
use App\Enums\FinanceOperationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FinanceOperation extends Model
{
    protected $fillable = [
        'type',
        'status',
        'reference',
        'idempotency_key',
        'initiated_by_user_id',
        'confirmed_by_user_id',
        'rejected_by_user_id',
        'occurred_at',
        'confirmed_at',
        'rejected_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'type' => FinanceOperationType::class,
            'status' => FinanceOperationStatus::class,
            'occurred_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by_user_id');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by_user_id');
    }

    public function transactionLinks(): HasMany
    {
        return $this->hasMany(FinanceOperationTransaction::class);
    }

    public function teamInflowLink(): HasOne
    {
        return $this->hasOne(FinanceOperationTransaction::class)
            ->where('role', FinanceOperationTransactionRole::TeamInflow->value);
    }

    public function transactions(): BelongsToMany
    {
        return $this->belongsToMany(Transaction::class, 'finance_operation_transactions')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function teamContribution(): HasOne
    {
        return $this->hasOne(TeamContribution::class);
    }
}
