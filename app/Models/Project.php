<?php

namespace App\Models;

use App\Enums\FinanceScopeType;
use App\Models\Concerns\HasScopedDateAnchors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends Model
{
    use HasScopedDateAnchors;
    use SoftDeletes;

    protected function scopedDateFields(): array { return ['starts_at', 'ends_at']; }

    protected function scopedDateEntityType(): string { return 'project'; }

    protected $fillable = [
        'finance_scope_id',
        'created_by_user_id',
        'name',
        'code',
        'description',
        'status',
        'color',
        'starts_at',
        'ends_at',
        'is_active',
    ];

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    protected function casts(): array
    {
        return [
            'starts_at' => 'date',
            'ends_at' => 'date',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $project): void {
            $valid = $project->finance_scope_id && FinanceScope::query()
                ->whereKey($project->finance_scope_id)->where('type', FinanceScopeType::Project->value)
                ->whereHas('parent', fn ($query) => $query->where('type', FinanceScopeType::Organization->value))
                ->exists();
            if (! $valid) {
                throw new \LogicException('A project must have an explicit project finance scope.');
            }
        });
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function financeScope(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function subCategories(): HasMany
    {
        return $this->hasMany(SubCategory::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class);
    }

    public function goals(): HasMany
    {
        return $this->hasMany(Goal::class);
    }
}
