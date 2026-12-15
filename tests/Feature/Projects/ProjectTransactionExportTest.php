<?php

namespace Tests\Feature\Projects;

use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectTransactionExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_csv_export_includes_local_category_and_excludes_other_scopes(): void
    {
        $fixture = $this->fixture(['transactions.export']);

        $response = $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/transactions/export")
            ->assertOk();

        $csv = $response->streamedContent();

        $this->assertStringContainsString('project_code,project_name,transaction_date,name,account,project_category,project_sub_category,type,amount', $csv);
        $this->assertStringNotContainsString('common_category', $csv);
        $this->assertStringContainsString('Allowed project only', $csv);
        $this->assertStringContainsString('PROJECT-A', $csv);
        $this->assertStringContainsString('Project Category', $csv);
        $this->assertStringNotContainsString('Blocked project transaction', $csv);
        $this->assertStringNotContainsString('Other project transaction', $csv);
        $this->assertStringNotContainsString('Missing local category', $csv);
    }

    /**
     * @param  list<string>  $permissions
     * @return array<string, mixed>
     */
    private function fixture(array $permissions): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $otherProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $role = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-transaction-exporter',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permissions);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        \App\Models\FinanceScopeMember::create([
            'finance_scope_id' => $project->finance_scope_id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);

        [, $commonSub] = $this->categoryTree('Common');
        [, $projectSub] = $this->categoryTree('Project', $project);
        [, $blockedProjectSub] = $this->categoryTree('Blocked Project', $project);
        [, $otherProjectSub] = $this->categoryTree('Other Project', $otherProject);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $commonSub->id],
            ['type' => 'sub_category', 'id' => $projectSub->id],
        ]);

        $projectAccount = Account::create(['created_by_user_id' => $user->id, 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'Project Wallet']);
        $otherProjectAccount = Account::create(['created_by_user_id' => $user->id, 'project_id' => $otherProject->id, 'finance_scope_id' => $otherProject->finance_scope_id, 'name' => 'Other Wallet']);

        $this->transaction($user, $projectAccount, $project, 'Allowed project only', '200.000', null, $projectSub);
        $this->transaction($user, $projectAccount, $project, 'Missing local category', '150.000', $blockedProjectSub, $projectSub);
        $this->transaction($user, $projectAccount, $project, 'Blocked project transaction', '400.000', null, $blockedProjectSub);
        $this->transaction($user, $otherProjectAccount, $otherProject, 'Other project transaction', '500.000', null, $otherProjectSub);

        return [
            'user' => $user,
            'project' => $project,
        ];
    }

    /**
     * @return array{Category, SubCategory}
     */
    private function categoryTree(string $name, ?Project $project = null): array
    {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'name' => "{$name} Category",
            'type' => 'expense',
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $category->finance_scope_id,
            'category_id' => $category->id,
            'name' => "{$name} Sub",
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return [$category, $subCategory];
    }

    private function transaction(
        User $user,
        Account $account,
        Project $project,
        string $name,
        string $amount,
        ?SubCategory $commonSubCategory = null,
        ?SubCategory $projectSubCategory = null,
    ): Transaction {
        return Transaction::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $commonSubCategory?->id ?? $projectSubCategory?->id,
            'global_sub_category_id' => $commonSubCategory?->id,
            'project_sub_category_id' => $projectSubCategory?->id,
            'type' => TransactionType::Expense->value,
            'status' => 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => '2026-07-10',
        ]);
    }
}
