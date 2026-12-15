<?php

namespace Tests\Feature\Database;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Goal;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeedDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_seed_data_is_enough_to_run_the_app(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);

        $this->assertDatabaseHas('users', ['email' => 'admin@example.test']);
        $this->assertDatabaseHas('users', ['email' => 'user@example.test']);
        $this->assertSame(6, Account::count());
        $this->assertGreaterThanOrEqual(40, Transaction::whereIn('type', ['income', 'expense'])->count());
        $this->assertGreaterThanOrEqual(4, Transaction::whereIn('type', ['upcoming_income', 'upcoming_expense'])->count());
        $this->assertGreaterThanOrEqual(3, Budget::count());
        $this->assertGreaterThanOrEqual(2, Goal::count());
        $this->assertDatabaseHas('settings', ['key' => 'application']);
    }
}
