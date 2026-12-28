<?php

namespace App\Models;

use App\Models\Concerns\HasFinanceScope;
use App\Models\Concerns\HasScopeWriteFence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SubCategory extends Model
{
    use HasFinanceScope;
    use HasScopeWriteFence;
    use SoftDeletes;

    protected $fillable = [
        'project_id',
        'finance_scope_id',
        'category_id',
        'parent_id',
        'depth',
        'path',
        'name',
        'description',
        'color',
        'icon',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'depth' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class)->withTrashed();
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id')->withTrashed();
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    public function ancestors()
    {
        $ids = collect(explode('/', trim((string) $this->path, '/')))
            ->filter()
            ->map(fn (string $id): int => (int) $id)
            ->reject(fn (int $id): bool => $id === (int) $this->id)
            ->values()
            ->all();

        return self::query()->whereIn('id', $ids);
    }

    public function descendants()
    {
        return self::query()
            ->where('category_id', $this->category_id)
            ->where('path', 'like', '%/'.$this->id.'/%')
            ->where('id', '!=', $this->id);
    }

    public function isDescendantOf(self $ancestor): bool
    {
        return str_contains((string) $this->path, '/'.$ancestor->id.'/') && (int) $this->id !== (int) $ancestor->id;
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class);
    }

    public function sourceCategoryMappings(): HasMany
    {
        return $this->hasMany(FinanceCategoryMapping::class, 'source_sub_category_id');
    }

    public function targetCategoryMappings(): HasMany
    {
        return $this->hasMany(FinanceCategoryMapping::class, 'target_sub_category_id');
    }
}
