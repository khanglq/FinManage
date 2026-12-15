<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeamFinanceSetting extends Model
{
    protected $fillable = [
        'finance_scope_id',
        'default_contribution_account_id',
        'default_contribution_sub_category_id',
        'updated_by_user_id',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class, 'finance_scope_id');
    }

    public function defaultContributionAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'default_contribution_account_id');
    }

    public function defaultContributionSubCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class, 'default_contribution_sub_category_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
