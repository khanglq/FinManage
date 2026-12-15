<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class DefaultOrganizationScopeService
{
    public const CODE = 'default-organization';

    public const NAME = 'Default Organization';

    public function getOrCreate(): FinanceScope
    {
        if (! Schema::hasTable('finance_scopes')) {
            throw new RuntimeException('finance_scopes table is required before resolving default organization scope.');
        }

        return FinanceScope::query()->firstOrCreate(
            [
                'type' => FinanceScopeType::Organization->value,
                'code' => self::CODE,
            ],
            [
                'name' => self::NAME,
                'status' => 'active',
            ],
        );
    }

    public function id(): int
    {
        return (int) $this->getOrCreate()->getKey();
    }
}
