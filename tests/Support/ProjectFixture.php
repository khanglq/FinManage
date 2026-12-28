<?php

namespace Tests\Support;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Services\Scopes\DefaultOrganizationScopeService;

final class ProjectFixture
{
    public static function create(array $attributes): Project
    {
        if (empty($attributes['finance_scope_id'])) {
            $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
            $scope = FinanceScope::create([
                'type' => FinanceScopeType::Project,
                'parent_scope_id' => $organization->id,
                'owner_user_id' => $attributes['created_by_user_id'] ?? null,
                'created_by_user_id' => $attributes['created_by_user_id'] ?? null,
                'name' => $attributes['name'],
                'code' => $attributes['code'],
                'status' => $attributes['status'] ?? 'active',
                'currency_code' => $attributes['currency_code'] ?? 'VND',
                'business_timezone' => $organization->business_timezone,
            ]);
            $attributes['finance_scope_id'] = $scope->id;
        }

        unset($attributes['currency_code']);

        return Project::create($attributes);
    }
}
