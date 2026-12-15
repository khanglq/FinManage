<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DemoSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call([
            SystemSeeder::class,
            UserSeeder::class,
            AccountSeeder::class,
            CategorySeeder::class,
            SubCategorySeeder::class,
            CategoryScopeSeeder::class,
            TransactionSeeder::class,
            BudgetSeeder::class,
            GoalSeeder::class,
            DemoOrganizationSeeder::class,
            PersonalDemoSeeder::class,
        ]);
    }
}
