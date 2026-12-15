<?php

namespace Tests\Feature\Seeders;

use App\Models\Budget;
use Database\Seeders\BudgetSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SubCategorySeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_budget_seeder_can_run_repeatedly(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(UserSeeder::class);
        $this->seed(CategorySeeder::class);
        $this->seed(SubCategorySeeder::class);

        $this->seed(BudgetSeeder::class);
        $this->seed(BudgetSeeder::class);

        $this->assertSame(3, Budget::query()->count());
    }
}
