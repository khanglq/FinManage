<?php

namespace App\Models;

use App\Enums\TeamContributionEntryMode;
use App\Models\Concerns\HasScopedDateAnchors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TeamContribution extends Model
{
    use HasScopedDateAnchors;

    protected function scopedDateFields(): array { return ['contributed_at']; }
    protected function scopedDateEntityType(): string { return 'team_contribution'; }

    public function contributedAtAnchor(): HasOne
    {
        return $this->hasOne(ScopeTimeAnchor::class, 'entity_id')
            ->where('entity_type', 'team_contribution')->where('field_key', 'contributed_at');
    }

    protected $fillable = [
        'finance_operation_id',
        'finance_scope_id',
        'contributor_user_id',
        'entry_mode',
        'amount',
        'contributed_at',
    ];

    protected function casts(): array
    {
        return [
            'entry_mode' => TeamContributionEntryMode::class,
            'amount' => 'decimal:3',
            'contributed_at' => 'date',
        ];
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(FinanceOperation::class, 'finance_operation_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class, 'finance_scope_id');
    }

    public function contributor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contributor_user_id');
    }
}
