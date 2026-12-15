<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceCategoryMapping extends Model
{
    protected $fillable = [
        'source_sub_category_id',
        'target_scope_id',
        'target_sub_category_id',
        'mapping_type',
        'allocation_percent',
        'priority',
        'effective_from',
        'effective_to',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'allocation_percent' => 'decimal:2',
            'priority' => 'integer',
            'effective_from' => 'date',
            'effective_to' => 'date',
        ];
    }

    public function sourceSubCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class, 'source_sub_category_id')->withTrashed();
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
