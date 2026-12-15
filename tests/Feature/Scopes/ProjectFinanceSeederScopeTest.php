<?php

namespace Tests\Feature\Scopes;

use App\Models\Project;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Database\Seeders\ProjectFinanceE2ESeeder;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

class ProjectFinanceSeederScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_finance_records_supply_scope_without_model_inference(): void
    {
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Scope project', 'code' => 'SCOPE-PROJECT'])->refresh();
        $organization = app(DefaultOrganizationScopeService::class)->id();
        $seeder = new ProjectFinanceE2ESeeder;
        $invoke = static fn (string $method, ...$args) => (new ReflectionMethod($seeder, $method))->invoke($seeder, ...$args);

        EloquentModel::withoutEvents(function () use ($owner, $project, $organization, $invoke): void {
            foreach ([null, $project] as $current) {
                $expected = $current?->finance_scope_id ?? $organization;
                $suffix = $current ? 'Project' : 'Organization';
                $category = $invoke('category', $current, "Seed {$suffix}", 'expense', '#123456');
                $leaf = $invoke('subCategory', $current, $category, 'Leaf');
                $account = $invoke('account', $owner, $current, "Wallet {$suffix}", "WALLET-{$suffix}", '0');
                $transaction = $invoke('transaction', $owner, $current, $account, "TX-{$suffix}", [
                    'name' => "Expense {$suffix}", 'amount' => '1',
                    'sub_category_id' => $leaf->id,
                ]);

                foreach ([$category, $leaf, $account, $transaction] as $record) {
                    $this->assertSame((int) $expected, (int) $record->finance_scope_id);
                }
            }
        });
    }
}
