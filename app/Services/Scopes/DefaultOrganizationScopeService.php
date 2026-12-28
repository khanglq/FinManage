<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use Illuminate\Support\Facades\DB;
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

        return DB::transaction(fn () => FinanceScope::query()->firstOrCreate(
            [
                'type' => FinanceScopeType::Organization->value,
                'code' => self::CODE,
            ],
            fn () => [
                'name' => self::NAME,
                ...Schema::hasColumn('finance_scopes', 'currency_code')
                    ? ['currency_code' => app(\App\Services\Finance\CurrencyCatalog::class)->forNewScope()] : [],
                'status' => 'active',
                ...Schema::hasColumn('finance_scopes', 'business_timezone')
                    ? ['business_timezone' => app(BusinessTimezone::class)->forNewScope()] : [],
            ],
        ));
    }

    public function id(): int
    {
        return (int) $this->getOrCreate()->getKey();
    }
}
