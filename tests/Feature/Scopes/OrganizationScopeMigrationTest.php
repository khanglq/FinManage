<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Goal;
use App\Models\Project;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrganizationScopeMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_organization_scope_is_created_once(): void
    {
        $this->assertSame(1, FinanceScope::query()
            ->where('type', 'organization')
            ->where('code', 'default-organization')
            ->count());

        $this->assertDatabaseHas('finance_scopes', [
            'type' => 'organization',
            'code' => 'default-organization',
            'name' => 'Default Organization',
            'status' => 'active',
        ]);
    }

    public function test_finance_tables_have_finance_scope_owner_column(): void
    {
        foreach (['accounts', 'categories', 'sub_categories', 'transactions', 'budgets', 'goals'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'finance_scope_id'), "Missing {$table}.finance_scope_id");
        }
    }

    public function test_project_scopes_have_default_organization_parent(): void
    {
        $project = $this->createProject('Project A')->refresh();
        $defaultOrganization = $this->defaultOrganization();

        $this->assertSame($defaultOrganization->id, $project->financeScope?->parent_scope_id);
        $this->assertSame('project', $project->financeScope?->type->value);
    }

    public function test_global_finance_rows_keep_explicit_default_organization_scope(): void
    {
        $user = User::factory()->create();
        $defaultOrganization = $this->defaultOrganization();

        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Income', 'type' => 'income']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Salary']);
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Main Wallet']);
        $transaction = Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'global_sub_category_id' => $subCategory->id,
            'type' => 'income',
            'name' => 'Salary',
            'amount' => 1000,
            'transaction_date' => '2026-07-05',
        ]);
        $budget = Budget::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'sub_category_id' => $subCategory->id,
            'global_sub_category_id' => $subCategory->id,
            'period_start' => '2026-07-01',
            'amount' => 500,
        ]);
        $goal = Goal::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'name' => 'Emergency Fund',
            'target_amount' => 5000,
        ]);

        foreach ([$category, $subCategory, $account, $transaction, $budget, $goal] as $model) {
            $this->assertSame($defaultOrganization->id, $model->refresh()->finance_scope_id);
        }
    }

    public function test_project_finance_rows_keep_explicit_project_scope(): void
    {
        $user = User::factory()->create();
        $project = $this->createProject('Project B')->refresh();
        $projectScopeId = (int) $project->finance_scope_id;

        $category = Category::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'name' => 'Build', 'type' => 'expense']);
        $subCategory = SubCategory::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'category_id' => $category->id, 'name' => 'Contractor']);
        $account = Account::create(['finance_scope_id' => $project->finance_scope_id, 'created_by_user_id' => $user->id, 'project_id' => $project->id, 'name' => 'Project Wallet']);
        $transaction = Transaction::create(['finance_scope_id' => $project->finance_scope_id,
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'project_sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'name' => 'Build feature',
            'amount' => 300,
            'transaction_date' => '2026-07-05',
        ]);
        $budget = Budget::create(['finance_scope_id' => $project->finance_scope_id,
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'sub_category_id' => $subCategory->id,
            'project_sub_category_id' => $subCategory->id,
            'period_start' => '2026-07-01',
            'amount' => 900,
        ]);
        $goal = Goal::create(['finance_scope_id' => $project->finance_scope_id,
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'account_id' => $account->id,
            'name' => 'Project reserve',
            'target_amount' => 1000,
        ]);

        foreach ([$category, $subCategory, $account, $transaction, $budget, $goal] as $model) {
            $this->assertSame($projectScopeId, $model->refresh()->finance_scope_id);
        }
    }

    public function test_explicitly_scoped_finance_rows_are_created_once(): void
    {
        $user = User::factory()->create();
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Expense', 'type' => 'expense']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Food']);
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Cash']);

        Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'global_sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'name' => 'Lunch',
            'amount' => 10,
            'transaction_date' => '2026-07-05',
        ]);

        $this->assertDatabaseCount('accounts', 1);
        $this->assertDatabaseCount('categories', 1);
        $this->assertDatabaseCount('sub_categories', 1);
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_demo_seeder_assigns_organization_and_personal_scopes_to_finance_rows(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $defaultOrganization = $this->defaultOrganization();

        foreach (['accounts', 'categories', 'sub_categories', 'transactions', 'budgets', 'goals'] as $table) {
            $this->assertSame(
                0,
                DB::table($table)->whereNull('finance_scope_id')->count(),
                "Seeded {$table} rows must have a finance scope.",
            );

            $this->assertGreaterThan(
                0,
                DB::table($table)->where('finance_scope_id', $defaultOrganization->id)->count(),
                "Seeded {$table} must include default organization data.",
            );
            $this->assertGreaterThan(
                0,
                DB::table($table)->whereIn('finance_scope_id', FinanceScope::where('type', 'personal')->select('id'))->count(),
                "Seeded {$table} must include personal data.",
            );
        }
    }

    private function defaultOrganization(): FinanceScope
    {
        return FinanceScope::query()
            ->where('type', 'organization')
            ->where('code', 'default-organization')
            ->sole();
    }

    private function createProject(string $name): Project
    {
        return \Tests\Support\ProjectFixture::create([
            'name' => $name,
            'code' => strtoupper(str_replace(' ', '-', $name)).'-'.uniqid(),
            'status' => 'active',
        ]);
    }
}
