<?php

namespace App\Models;

use App\Enums\FinanceScopeType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class FinanceScope extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'type',
        'parent_scope_id',
        'owner_user_id',
        'created_by_user_id',
        'name',
        'code',
        'status',
        'business_timezone',
        'currency_code',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'type' => FinanceScopeType::class,
            'metadata' => 'array',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_scope_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_scope_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(FinanceScopeMember::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(FinanceScopeInvitation::class);
    }

    public function teamTransactionSplits(): HasMany
    {
        return $this->hasMany(TeamTransactionSplit::class);
    }

    public function teamSettlementBatches(): HasMany
    {
        return $this->hasMany(TeamSettlementBatch::class);
    }

    public function teamMemberSettlements(): HasMany
    {
        return $this->hasMany(TeamMemberSettlement::class);
    }

    public function teamSettlementPayments(): HasMany
    {
        return $this->hasMany(TeamSettlementPayment::class);
    }

    public function categoryMappings(): HasMany
    {
        return $this->hasMany(FinanceCategoryMapping::class, 'target_scope_id');
    }

    public function transactionCategoryOverrides(): HasMany
    {
        return $this->hasMany(TransactionCategoryOverride::class, 'target_scope_id');
    }
}
