<?php

namespace App\Models;

use App\Models\Concerns\HasFinanceScope;
use App\Models\Concerns\HasScopeWriteFence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Category extends Model
{
    use HasFinanceScope;
    use HasScopeWriteFence;
    use SoftDeletes;

    protected $fillable = [
        'project_id',
        'finance_scope_id',
        'name',
        'type',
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
        ];
    }

    public function subCategories(): HasMany
    {
        return $this->hasMany(SubCategory::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
