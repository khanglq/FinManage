<?php

namespace Tests\Feature\Reports;

use App\Models\Account;
use App\Models\Category;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use App\Services\Reports\CategoryMappingService;
use App\Services\Reports\RollUpReportService;
use App\Services\Reports\TransactionCategoryOverrideService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RollUpNoDoubleCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_transaction_with_mapping_and_override_is_counted_once_under_override(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'Project CRM',
            'code' => 'CRM',
        ]);
        $organization = $project->financeScope->parent;
        $source = $this->subCategory('Freelancer', $project);
        $defaultTarget = $this->subCategory('Human Resources', scope: $organization);
        $overrideTarget = $this->subCategory('Marketing', scope: $organization);
        $role = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-rollup-reporter',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo(['reports.categories.view', 'transactions.view']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $project->financeScope, $role->id);
        \App\Models\FinanceScopeMember::create([
            'finance_scope_id' => $project->finance_scope_id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $source->id],
        ]);
        $account = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
        ]);
        $transaction = Transaction::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $source->id,
            'project_sub_category_id' => $source->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Freelancer invoice',
            'amount' => '100.000',
            'transaction_date' => '2026-07-10',
        ]);

        app(CategoryMappingService::class)->createMapping($source, $organization, $defaultTarget, $user);
        app(TransactionCategoryOverrideService::class)->setOverride(
            $transaction,
            $organization,
            $overrideTarget,
            $user,
        );

        $report = app(RollUpReportService::class)->handle($organization, $user);
        $allDrillDownRows = collect($report['rows'])->flatMap(fn (array $row): array => $row['transactions']);

        $this->assertSame(1, $report['totals']['transactions_count']);
        $this->assertSame(1, $allDrillDownRows->where('id', $transaction->id)->count());
        $this->assertNull(collect($report['rows'])->firstWhere('sub_category', 'Human Resources'));
        $this->assertSame('Marketing', $report['rows'][0]['sub_category']);
        $this->assertSame('override', $report['rows'][0]['transactions'][0]['resolution']);
    }

    private function subCategory(
        string $name,
        ?Project $project = null,
        mixed $scope = null,
    ): SubCategory {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $scope?->id ?? $project?->finance_scope_id,
            'name' => "{$name} Category",
            'type' => 'expense',
            'is_active' => true,
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $scope?->id ?? $project?->finance_scope_id,
            'category_id' => $category->id,
            'name' => $name,
            'is_active' => true,
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return $subCategory;
    }
}
