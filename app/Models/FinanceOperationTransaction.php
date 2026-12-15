<?php

namespace App\Models;

use App\Enums\FinanceOperationTransactionRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceOperationTransaction extends Model
{
    protected $fillable = [
        'finance_operation_id',
        'transaction_id',
        'role',
    ];

    protected function casts(): array
    {
        return [
            'role' => FinanceOperationTransactionRole::class,
        ];
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(FinanceOperation::class, 'finance_operation_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
