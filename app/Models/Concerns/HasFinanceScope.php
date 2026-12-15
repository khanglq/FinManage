<?php

namespace App\Models\Concerns;

use App\Models\FinanceScope;
use App\Models\Project;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait HasFinanceScope
{
    protected static function bootHasFinanceScope(): void
    {
        static::saving(function (Model $model): void {
            if ((int) $model->getAttribute('finance_scope_id') <= 0) {
                throw new \LogicException('Finance scope must be provided explicitly.');
            }
        });
    }

    public function financeScope(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class);
    }

    public function scopeForFinanceScope(Builder $query, FinanceScope|int $scope): Builder
    {
        $scopeId = $scope instanceof FinanceScope ? $scope->getKey() : $scope;

        return $query->where($query->getModel()->getTable().'.finance_scope_id', $scopeId);
    }

    public function scopeGlobal(Builder $query): Builder
    {
        return $query->where(
            $query->getModel()->getTable().'.finance_scope_id',
            app(DefaultOrganizationScopeService::class)->id(),
        );
    }

    public function scopeForProject(Builder $query, Project|int $project): Builder
    {
        $projectId = $project instanceof Project ? $project->getKey() : $project;

        $scopeId = $project instanceof Project
            ? $project->finance_scope_id
            : Project::query()->whereKey($projectId)->value('finance_scope_id');

        if ($scopeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where($query->getModel()->getTable().'.finance_scope_id', $scopeId);
    }

}
