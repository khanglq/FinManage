<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Permission\Models\Role as SpatieRole;

class Role extends SpatieRole
{
    protected $fillable = [
        'project_id',
        'finance_scope_id',
        'name',
        'slug',
        'guard_name',
        'display_name',
        'description',
        'is_system',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $role): void {
            if (blank($role->slug)) {
                $role->slug = $role->name;
            }

            if (blank($role->display_name)) {
                $role->display_name = $role->name;
            }

            if ($role->project_id === null && (int) ($role->finance_scope_id ?? 0) === 0) {
                $role->finance_scope_id = null;

                return;
            }

            if ($role->project_id !== null) {
                $projectScope = Project::query()->whereKey($role->project_id)->value('finance_scope_id');
                if (! $projectScope || (int) $role->finance_scope_id !== (int) $projectScope) {
                    throw new \LogicException('Project role must use its explicit project finance scope.');
                }
            }
        });
    }

    public function categoryPermissions(): HasMany
    {
        return $this->hasMany(RoleCategoryPermission::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function financeScope(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class);
    }
}
