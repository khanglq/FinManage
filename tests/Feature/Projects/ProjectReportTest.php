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
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_labels_follow_the_local_category(): void
    {
        $fixture = $this->fixture();
        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/reports')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('project_category_rows', 1)
                ->where('project_category_rows.0.sub_category', 'Project Sub')
                ->where('project_category_rows.0.expense_total', '600.000'));
    }

    public function test_project_report_does_not_combine_different_currencies(): void
    {
        $fixture = $this->fixture();
        $original = Transaction::where('name', 'Project common only')->firstOrFail();
        $usd = Account::create(['created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'Dollar wallet', 'opening_balance' => '0', 'currency' => 'USD']);
        $entry = $original->replicate();
        $entry->account_id = $usd->id;
        $entry->name = 'USD project expense';
        $entry->amount = '5.25';
        $entry->save();
        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/reports')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('summary', null)->has('summary_by_currency', 2)
                ->where('summary_by_currency.VND.expense_total', '600.000')
                ->where('summary_by_currency.USD.expense_total', '5.250')
                ->missing('common_category_rows'));
    }

    public function test_project_report_excludes_unsettled_and_voided_entries(): void
    {
        $fixture = $this->fixture();
        $original = Transaction::where('name', 'Project common only')->firstOrFail();
        foreach ([['pending', 'expense'], ['rejected', 'expense'], ['upcoming', 'upcoming_expense']] as [$status, $type]) {
            $entry = $original->replicate();
            $entry->name = 'Ignored '.$status;
            $entry->amount = '1000';
            $entry->status = $status;
            $entry->type = $type;
            $entry->save();
        }
        $voided = $original->replicate();
        $voided->name = 'Ignored voided';
        $voided->amount = '1000';
        $voided->save();
        $voided->delete();
        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/reports')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('summary.expense_total', '600.000')->where('summary.transactions_count', 3)
                ->missing('common_category_rows'));
    }

    public function test_project_report_uses_selected_project_and_local_category_scope(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/reports")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Reports')
                ->where('project.id', $fixture['project']->id)
                ->where('summary.expense_total', '600.000')
                ->where('summary.transactions_count', 3)
                ->has('project_category_rows', 1)
                ->where('project_category_rows.0.sub_category', 'Project Sub')
                ->where('project_category_rows.0.expense_total', '600.000')
                ->where('project_category_rows.0.transactions_count', 3)
                ->missing('common_category_rows'));
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $otherProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $role = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-report-viewer',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo('reports.categories.view');
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);

        [, $projectSub] = $this->categoryTree('Project', $project);
        [, $blockedProjectSub] = $this->categoryTree('Blocked Project', $project);
        [, $otherProjectSub] = $this->categoryTree('Other Project', $otherProject);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $projectSub->id],
        ]);

        $projectAccount = Account::create(['created_by_user_id' => $user->id, 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'Project Wallet', 'currency' => 'VND']);
        $otherProjectAccount = Account::create(['created_by_user_id' => $user->id, 'project_id' => $otherProject->id, 'finance_scope_id' => $otherProject->finance_scope_id, 'name' => 'Other Wallet']);

        $this->transaction($user, $projectAccount, $project, 'Project common only', '100.000', $projectSub);
        $this->transaction($user, $projectAccount, $project, 'Project project only', '200.000', $projectSub);
        $this->transaction($user, $projectAccount, $project, 'Project dual', '300.000', $projectSub);
        $this->transaction($user, $projectAccount, $project, 'Project blocked dual', '400.000', $blockedProjectSub);
        $this->transaction($user, $otherProjectAccount, $otherProject, 'Other project dual', '500.000', $otherProjectSub);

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
        SubCategory $projectSubCategory,
    ): Transaction {
        return Transaction::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $projectSubCategory->id,
            'global_sub_category_id' => null,
            'project_sub_category_id' => $projectSubCategory->id,
            'type' => TransactionType::Expense->value,
            'status' => 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => '2026-07-10',
        ]);
    }
}
