<?php

namespace Database\Seeders;

use App\Models\Budget;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

class BudgetSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $financeScopeId = app(DefaultOrganizationScopeService::class)->id();
        $periodStart = CarbonImmutable::now()->startOfMonth()->toDateString();

        foreach ([
            'Lunch' => '4000000.000',
            'Fuel' => '1500000.000',
            'Course' => '3000000.000',
        ] as $subCategoryName => $amount) {
            $subCategoryId = SubCategory::where('finance_scope_id', $financeScopeId)->where('name', $subCategoryName)->firstOrFail()->id;
            $budget = Budget::query()
                ->where('finance_scope_id', $financeScopeId)
                ->where('sub_category_id', $subCategoryId)
                ->whereDate('period_start', $periodStart)
                ->first();

            $attributes = [
                'created_by_user_id' => $admin->id,
                'finance_scope_id' => $financeScopeId,
                'sub_category_id' => $subCategoryId,
                'period_start' => $periodStart,
                'amount' => $amount,
                'is_active' => true,
            ];

            if ($budget) {
                $budget->update($attributes);
            } else {
                Budget::create([
                    ...$attributes,
                    'currency_snapshot' => 'VND',
                    'scope_key' => Budget::scopeKeyFor(null, $subCategoryId),
                ]);
            }
        }
    }
}
