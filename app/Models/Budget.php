<?php

namespace App\Models;

use App\Models\Concerns\HasFinanceScope;
use App\Services\ApplicationSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Budget extends Model
{
    use HasFinanceScope;
    use SoftDeletes;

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
        static::creating(function (Budget $budget): void {
            if (! $budget->currency_snapshot) {
                $budget->currency_snapshot = strtoupper((string) (app(ApplicationSettings::class)->get()['currency'] ?? config('finmanage.currency', 'VND')));
            }
        });
        static::saving(function (Budget $budget): void {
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

    private function updateScopeKey(): void
    {
        $this->scope_key = self::scopeKeyFor(
            $this->project_id === null ? null : (int) $this->project_id,
            $this->sub_category_id === null ? null : (int) $this->sub_category_id,
        );
    }
}
