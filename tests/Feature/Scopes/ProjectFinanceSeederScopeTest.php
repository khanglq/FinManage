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

    public function test_full_project_finance_fixture_seeder_runs_on_an_empty_test_database(): void
    {
        $connection = \Illuminate\Support\Facades\DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('The destructive fixture seeder may only run on the approved in-memory database.');
        }
        $previousStorage = app()->storagePath();
        $run = base_path('.local-work/runs/phpunit/p12-seeder/'.now()->setTimezone('Asia/Ho_Chi_Minh')->format('Ymd-His').'-test-'.str()->uuid().'/storage');
        if (! mkdir($run.'/app', 0777, true)) {
            throw new \RuntimeException('Unable to create isolated fixture output directory.');
        }
        try {
            app()->useStoragePath($run);
            $this->seed(ProjectFinanceE2ESeeder::class);
            foreach (['FACTORY-A', 'FACTORY-B'] as $code) {
                $project = Project::query()->where('code', $code)->firstOrFail();
                $scope = $project->financeScope()->firstOrFail();
                $this->assertSame('project', $scope->type->value);
                $this->assertSame($project->code, $scope->code);
                $this->assertSame($project->name, $scope->name);
            }
            $this->assertFileExists($run.'/app/project-finance-e2e-fixture.json');
        } finally {
            app()->useStoragePath($previousStorage);
        }
    }

    public function test_seeded_project_creates_an_explicit_scope_and_keeps_the_pair_consistent(): void
    {
        $owner = User::factory()->create();
        $seeder = new ProjectFinanceE2ESeeder;
        $method = new ReflectionMethod($seeder, 'project');
        $project = $method->invoke($seeder, $owner, 'Fixture Project', 'FIXTURE-PROJECT');
        $scope = $project->financeScope()->firstOrFail();
        $this->assertSame('project', $scope->type->value);
        $this->assertSame(app(DefaultOrganizationScopeService::class)->id(), $scope->parent_scope_id);
        $this->assertSame($project->name, $scope->name);
        $this->assertSame($project->code, $scope->code);
        $this->assertSame($project->status, $scope->status);

        $again = $method->invoke($seeder, $owner, 'Renamed fixture', 'FIXTURE-PROJECT');
        $this->assertSame($project->id, $again->id);
        $this->assertSame($scope->id, $again->finance_scope_id);
        $this->assertSame($again->name, $again->financeScope()->firstOrFail()->name);
    }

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
