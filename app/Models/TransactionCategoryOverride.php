<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionCategoryOverride extends Model
{
    protected $fillable = [
        'transaction_id',
        'target_scope_id',
        'target_sub_category_id',
        'created_by_user_id',
    ];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function targetScope(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class, 'target_scope_id');
    }

    public function targetSubCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class, 'target_sub_category_id')->withTrashed();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
