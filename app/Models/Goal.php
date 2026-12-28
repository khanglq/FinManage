<?php

namespace App\Models;

use App\Models\Concerns\HasFinanceScope;
use App\Models\Concerns\HasScopedDateAnchors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

class Goal extends Model
{
    use HasFinanceScope;
    use HasScopedDateAnchors;
    use SoftDeletes;

    protected function scopedDateFields(): array { return ['target_date']; }
    protected function scopedDateEntityType(): string { return 'goal'; }

    protected $fillable = [
        'created_by_user_id',
        'project_id',
        'finance_scope_id',
        'account_id',
        'name',
        'opening_amount',
        'target_amount',
        'deposit_amount',
        'target_date',
        'status',
        'description',
    ];

    protected $appends = ['progress_amount', 'remaining_amount', 'progress_percent'];

    protected function casts(): array
    {
        return [
            'opening_amount' => 'decimal:3',
            'target_amount' => 'decimal:3',
            'deposit_amount' => 'decimal:3',
            'target_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Goal $goal): void {
            $currency = FinanceScope::query()->whereKey($goal->finance_scope_id)->value('currency_code');
            if ($currency === null) {
                if (! $goal->exists || $goal->isDirty(['opening_amount', 'target_amount', 'deposit_amount', 'account_id'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['currency' => __('lang.scope_currency_unreconciled')]);
                }

                return;
            }
            if ($goal->account_id) {
                $account = Account::withTrashed()->whereKey($goal->account_id)->where('finance_scope_id', $goal->finance_scope_id)->first();
                if (! $account || $account->currency !== $currency) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['account_id' => __('lang.transaction_currency_mismatch')]);
                }
            }
            foreach (['opening_amount', 'target_amount', 'deposit_amount'] as $field) {
                if ((! $goal->exists || $goal->isDirty($field)) && $goal->$field !== null) {
                    app(\App\Services\Finance\MoneyAmountPrecision::class)->assertAllowed((string) $goal->$field, $currency, $field);
                }
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withTrashed();
    }

    public function progressHistory(): HasMany
    {
        return $this->hasMany(GoalProgressHistory::class)->select(['id', 'goal_id', 'amount', 'recorded_on'])->orderByDesc('recorded_on')->orderByDesc('id');
    }

    /** @param array<string, mixed> $attributes @return array<string, mixed> */
    public function attributesForEdit(array $attributes): array
    {
        if (isset($attributes['deposit_amount']) && ! BigDecimal::of((string) $attributes['deposit_amount'])->isEqualTo((string) $this->deposit_amount)) {
            throw ValidationException::withMessages(['deposit_amount' => __('lang.goal_progress_use_deposit')]);
        }

        unset($attributes['deposit_amount']);

        return $attributes;
    }

    public function getProgressAmountAttribute(): string
    {
        return (string) BigDecimal::of((string) $this->opening_amount)->plus((string) $this->deposit_amount)->toScale(3);
    }

    public function getRemainingAmountAttribute(): string
    {
        $remaining = BigDecimal::of((string) $this->target_amount)->minus($this->progress_amount);
        return (string) ($remaining->isNegative() ? BigDecimal::zero() : $remaining)->toScale(3);
    }

    public function getProgressPercentAttribute(): float
    {
        if ((float) $this->target_amount <= 0) {
            return 0.0;
        }

        return round(min(((float) $this->progress_amount / (float) $this->target_amount) * 100, 100), 2);
    }
}
