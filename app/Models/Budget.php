<?php

namespace App\Models;

use App\Models\Concerns\HasFinanceScope;
use App\Models\Concerns\HasScopedDateAnchors;
use App\Models\Concerns\HasPublishedPeriodSlot;
use App\Services\Finance\BudgetProgress;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Budget extends Model
{
    use HasFinanceScope;
    use HasScopedDateAnchors;
    use HasPublishedPeriodSlot;
    use SoftDeletes;

    protected function scopedDateFields(): array { return ['period_start']; }
    protected function scopedDateEntityType(): string { return 'budget'; }

    protected $fillable = [
        'created_by_user_id',
        'project_id',
        'finance_scope_id',
        'sub_category_id',
        'scope_key',
        'period_start',
        'amount',
        'currency_snapshot',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'amount' => 'decimal:3',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Budget $budget): void {
            if ($budget->exists && $budget->isDirty('currency_snapshot')
                && $budget->getRawOriginal('currency_snapshot') !== null
                && $budget->getRawOriginal('currency_snapshot') !== $budget->currency_snapshot) {
                throw \Illuminate\Validation\ValidationException::withMessages(['currency_snapshot' => __('lang.budget_currency_immutable')]);
            }
            if (! $budget->exists || $budget->isDirty(['currency_snapshot', 'amount'])) {
                $budget->currency_snapshot = app(BudgetProgress::class)->currencyForWrite(
                    $budget, $budget->currency_snapshot, $budget->amount,
                );
            }
            $budget->updateScopeKey();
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

    public function subCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class)->withTrashed();
    }

    public static function scopeKeyFor(?int $projectId, ?int $subCategoryId): string
    {
        return sprintf(
            'project:%d|global:%d|project_category:%d',
            $projectId ?? 0,
            $projectId === null ? ($subCategoryId ?? 0) : 0,
            $projectId === null ? 0 : ($subCategoryId ?? 0),
        );
    }

    /** Preserve an unchanged projected day; a new period starts on the first of its month. */
    public function periodStartForEdit(string $input): string
    {
        $date = \Illuminate\Support\Carbon::parse($input)->toDateString();

        return $date === $this->period_start?->toDateString()
            ? $date
            : \Illuminate\Support\Carbon::parse($date)->startOfMonth()->toDateString();
    }

    public function scopeForPeriodMonth(\Illuminate\Database\Eloquent\Builder $query, string $date): \Illuminate\Database\Eloquent\Builder
    {
        $start = \Illuminate\Support\Carbon::parse($date)->startOfMonth();

        return $query->whereDate('period_start', '>=', $start->toDateString())
            ->whereDate('period_start', '<', $start->copy()->addMonth()->toDateString());
    }

    private function updateScopeKey(): void
    {
        $this->scope_key = self::scopeKeyFor(
            $this->project_id === null ? null : (int) $this->project_id,
            $this->sub_category_id === null ? null : (int) $this->sub_category_id,
        );
    }
}
