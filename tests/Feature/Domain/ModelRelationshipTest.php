<?php

namespace Tests\Feature\Domain;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Goal;
use App\Models\Project;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModelRelationshipTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_models_have_expected_relationships(): void
    {
        $user = User::factory()->create();
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'opening_balance' => '100.000']);
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Lunch']);
        $transaction = Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Lunch',
            'amount' => '50.000',
            'transaction_date' => now()->toDateString(),
        ]);
        Budget::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'sub_category_id' => $subCategory->id, 'period_start' => now()->startOfMonth()->toDateString(), 'amount' => '500.000']);
        Goal::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'account_id' => $account->id, 'name' => 'Fund', 'opening_amount' => '10.000', 'target_amount' => '100.000']);

        $this->assertTrue($transaction->account->is($account));
        $this->assertTrue($transaction->subCategory->is($subCategory));
        $this->assertTrue($subCategory->category->is($category));
        $this->assertSame(1, $user->createdAccounts()->count());
        $this->assertSame(1, $user->createdTransactions()->count());
        $this->assertSame(1, $user->createdBudgets()->count());
        $this->assertSame(1, $user->createdGoals()->count());
    }

    public function test_project_owns_finance_models_with_local_category_relationships(): void
    {
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ]);
        $commonCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Operations', 'type' => 'expense']);
        $commonSubCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $commonCategory->id, 'name' => 'Cloud']);
        $projectCategory = Category::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'name' => 'Build', 'type' => 'expense']);
        $projectSubCategory = SubCategory::create(['finance_scope_id' => $project->finance_scope_id,
            'project_id' => $project->id,
            'category_id' => $projectCategory->id,
            'name' => 'Materials',
        ]);
        $account = Account::create(['finance_scope_id' => $project->finance_scope_id,
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'name' => 'Project Wallet',
            'opening_balance' => '100.000',
        ]);
        $transaction = Transaction::create(['finance_scope_id' => $project->finance_scope_id,
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'account_id' => $account->id,
            'sub_category_id' => $projectSubCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Project spend',
            'amount' => '50.000',
            'transaction_date' => now()->toDateString(),
        ]);
        $budget = Budget::create(['finance_scope_id' => $project->finance_scope_id,
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'sub_category_id' => $projectSubCategory->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'amount' => '500.000',
        ]);
        $goal = Goal::create(['finance_scope_id' => $project->finance_scope_id,
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'account_id' => $account->id,
            'name' => 'Project reserve',
            'opening_amount' => '10.000',
            'target_amount' => '100.000',
        ]);

        $this->assertTrue($project->createdBy->is($user));
        $this->assertTrue($project->categories->contains($projectCategory));
        $this->assertTrue($project->subCategories->contains($projectSubCategory));
        $this->assertTrue($project->accounts->contains($account));
        $this->assertTrue($project->transactions->contains($transaction));
        $this->assertTrue($project->budgets->contains($budget));
        $this->assertTrue($project->goals->contains($goal));
        $this->assertTrue($transaction->project->is($project));
        $this->assertTrue($transaction->subCategory->is($projectSubCategory));
        $this->assertTrue($budget->project->is($project));
        $this->assertTrue($budget->subCategory->is($projectSubCategory));
        $this->assertTrue($account->project->is($project));
        $this->assertTrue($goal->project->is($project));
        $this->assertTrue($projectCategory->project->is($project));
        $this->assertTrue($projectSubCategory->project->is($project));
    }

    public function test_project_scopes_separate_global_and_project_records(): void
    {
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
        ]);
        $globalCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Global', 'type' => 'expense']);
        $projectCategory = Category::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'name' => 'Project', 'type' => 'expense']);
        $globalSubCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $globalCategory->id, 'name' => 'Global child']);
        $projectSubCategory = SubCategory::create(['finance_scope_id' => $project->finance_scope_id,
            'project_id' => $project->id,
            'category_id' => $projectCategory->id,
            'name' => 'Project child',
        ]);
        $globalAccount = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Global Wallet', 'opening_balance' => 0]);
        $projectAccount = Account::create(['finance_scope_id' => $project->finance_scope_id, 'created_by_user_id' => $user->id, 'project_id' => $project->id, 'name' => 'Project Wallet', 'opening_balance' => 0]);

        Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $globalAccount->id,
            'sub_category_id' => $globalSubCategory->id,
            'global_sub_category_id' => $globalSubCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Global transaction',
            'amount' => '50.000',
            'transaction_date' => now()->toDateString(),
        ]);
        Transaction::create(['finance_scope_id' => $project->finance_scope_id,
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'account_id' => $projectAccount->id,
            'sub_category_id' => $projectSubCategory->id,
            'project_sub_category_id' => $projectSubCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Project transaction',
            'amount' => '50.000',
            'transaction_date' => now()->toDateString(),
        ]);

        $this->assertSame([$globalCategory->id], Category::global()->pluck('id')->all());
        $this->assertSame([$projectCategory->id], Category::forProject($project)->pluck('id')->all());
        $this->assertSame([$globalSubCategory->id], SubCategory::global()->pluck('id')->all());
        $this->assertSame([$projectSubCategory->id], SubCategory::forProject($project->id)->pluck('id')->all());
        $this->assertSame([$globalAccount->id], Account::global()->pluck('id')->all());
        $this->assertSame([$projectAccount->id], Account::forProject($project)->pluck('id')->all());
        $this->assertSame(1, Transaction::global()->count());
        $this->assertSame(1, Transaction::forProject($project)->count());
    }
}
