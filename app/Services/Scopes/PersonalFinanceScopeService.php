<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class PersonalFinanceScopeService
{
    public function getOrCreateForUser(User $user): FinanceScope
    {
        return DB::transaction(function () use ($user): FinanceScope {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $scopes = FinanceScope::withTrashed()->where('type', FinanceScopeType::Personal->value)
                ->where('owner_user_id', $user->getKey())->limit(2)->get();
            if ($scopes->count() > 1) {
                throw new \LogicException('Multiple Personal workspaces require an approved data resolution.');
            }
            $scope = $scopes->first();
            if ($scope) {
                if ($scope->trashed() || $scope->status !== 'active') {
                    throw new AuthorizationException(__('lang.personal_workspace_inactive'));
                }

                return $scope;
            }

            return FinanceScope::query()->create([
                'type' => FinanceScopeType::Personal->value,
                'owner_user_id' => $user->getKey(),
                'status' => 'active',
                'created_by_user_id' => $user->getKey(),
                'name' => 'Personal Finance',
                'currency_code' => app(\App\Services\Finance\CurrencyCatalog::class)->forNewScope(),
                'business_timezone' => app(BusinessTimezone::class)->forNewScope(),
            ]);
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }
}
