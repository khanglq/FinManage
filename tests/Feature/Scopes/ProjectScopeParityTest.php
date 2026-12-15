<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Category;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Queries\DashboardSummaryQuery;
use App\Queries\ProjectTransactionQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectScopeParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_query_fails_closed_if_scope_is_unresolved(): void
    {
        $user = User::factory()->create();
        $project = $this->createProject('Project Scope')->refresh();
        $account = Account::create(['created_by_user_id' => $user->id, 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'Project Wallet']);
        $unresolved = new Project;
        $unresolved->id = $project->id;

        $this->assertTrue(Account::query()->forProject($project)->whereKey($account->id)->exists());
        $this->assertFalse(Account::query()->forProject($unresolved)->whereKey($account->id)->exists());
    }

    public function test_project_transaction_query_reads_only_active_project_scope(): void
    {
        $user = User::factory()->create();
        $projectA = $this->createProject('Project A')->refresh();
        $projectB = $this->createProject('Project B')->refresh();
        $this->grantProjectTransactionsView($user, $projectA);
        $this->grantProjectTransactionsView($user, $projectB);

        $transactionA = $this->projectTransaction($user, $projectA, 'Project A expense');
        $transactionB = $this->projectTransaction($user, $projectB, 'Project B expense');

        $itemsA = app(ProjectTransactionQuery::class)
            ->handle($user, $projectA)['items']
            ->getCollection()
            ->pluck('id')
            ->all();

        $itemsB = app(ProjectTransactionQuery::class)
            ->handle($user, $projectB)['items']
            ->getCollection()
            ->pluck('id')
            ->all();

        $this->assertContains($transactionA->id, $itemsA);
        $this->assertNotContains($transactionB->id, $itemsA);
        $this->assertContains($transactionB->id, $itemsB);
        $this->assertNotContains($transactionA->id, $itemsB);
    }

    public function test_project_category_grant_cannot_grant_access_to_another_leaf(): void
    {
        $user = User::factory()->create();
        $project = $this->createProject('Project stale category')->refresh();
        $this->grantProjectTransactionsView($user, $project);
        $transaction = $this->projectTransaction($user, $project, 'Hidden by current category');
        $allowedId = $transaction->sub_category_id;
        $denied = SubCategory::create([
            'finance_scope_id' => $project->finance_scope_id,
            'project_id' => $project->id,
            'category_id' => SubCategory::findOrFail($allowedId)->category_id,
            'name' => 'Denied leaf',
        ]);
        // Model an inconsistent historical record without going through the current writer.
        Transaction::query()->whereKey($transaction->id)->update(['sub_category_id' => $denied->id]);
        $transaction->refresh();
        $context = \App\Finance\FinanceContext::project($project);
        $service = app(\App\Services\Auth\CategoryScopeService::class);

        $this->assertFalse($service->applyToTransactions(Transaction::query(), $user, $context)->whereKey($transaction->id)->exists());
        $ids = app(ProjectTransactionQuery::class)->handle($user, $project)['items']->getCollection()->pluck('id')->all();
        $this->assertNotContains($transaction->id, $ids);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $service->authorizeTransaction($user, $transaction, $context);
    }

    public function test_dashboard_organization_summary_does_not_mix_project_rows(): void
    {
        $user = User::factory()->create();
        $project = $this->createProject('Project Dashboard')->refresh();
        $this->grantGlobalTransactionsView($user);
        $this->grantProjectTransactionsView($user, $project);

        $globalTransaction = $this->globalTransaction($user, 'Global income');
        $projectTransaction = $this->projectTransaction($user, $project, 'Project expense');

        $summary = app(DashboardSummaryQuery::class)->handle($user, \Carbon\CarbonImmutable::parse($globalTransaction->transaction_date), \App\Finance\FinanceContext::organization($globalTransaction->finance_scope_id));

        $recentTransactionIds = $summary['recent_transactions']->pluck('id')->all();
        $this->assertContains($globalTransaction->id, $recentTransactionIds);
        $this->assertNotContains($projectTransaction->id, $recentTransactionIds);
        $this->assertSame('100.000', $summary['summary']['income_total']);
    }

    public function test_project_transaction_create_ignores_malicious_finance_scope_payload(): void
    {
        $user = User::factory()->create();
        $project = $this->createProject('Project Payload')->refresh();
        $otherProject = $this->createProject('Other Project')->refresh();
        $this->grantProjectTransactionsView($user, $project, ['transactions.create']);
        $account = Account::create(['created_by_user_id' => $user->id, 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'Project Wallet']);
        [, $projectSubCategory] = $this->projectCategoryPair($project);
        $this->grantProjectCategory($user, $project, $projectSubCategory);

        $response = $this->actingAs($user)->post(route('projects.transactions.store', $project), [
            'finance_scope_id' => $otherProject->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $projectSubCategory->id,
            'type' => 'expense',
            'name' => 'Scoped expense',
            'amount' => 12,
            'transaction_date' => '2026-07-05',
        ]);

        $response->assertRedirect()->assertSessionHasNoErrors();
        $transaction = Transaction::query()->where('name', 'Scoped expense')->sole();

        $this->assertSame($project->id, (int) $transaction->project_id);
        $this->assertSame($project->finance_scope_id, $transaction->finance_scope_id);
        $this->assertNotSame($otherProject->finance_scope_id, $transaction->finance_scope_id);
    }

    private function globalTransaction(User $user, string $name): Transaction
    {
        $scopeId = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id();
        $category = Category::create(['finance_scope_id' => $scopeId, 'name' => $name.' Category', 'type' => 'income']);
        $subCategory = SubCategory::create(['finance_scope_id' => $scopeId, 'category_id' => $category->id, 'name' => $name.' Sub']);
        $account = Account::create(['finance_scope_id' => $scopeId, 'created_by_user_id' => $user->id, 'name' => $name.' Account']);
        $this->grantSubCategoryScope($user, $subCategory);

        return Transaction::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scopeId,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'global_sub_category_id' => $subCategory->id,
            'type' => 'income',
            'name' => $name,
            'amount' => 100,
            'transaction_date' => '2026-07-05',
        ]);
    }

    private function projectTransaction(User $user, Project $project, string $name): Transaction
    {
        [, $projectSubCategory] = $this->projectCategoryPair($project);
        $this->grantProjectCategory($user, $project, $projectSubCategory);
        $account = Account::create(['created_by_user_id' => $user->id, 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => $name.' Account']);

        return Transaction::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $projectSubCategory->id,
            'project_sub_category_id' => $projectSubCategory->id,
            'type' => 'expense',
            'name' => $name,
            'amount' => 50,
            'transaction_date' => '2026-07-05',
        ]);
    }

    /**
     * @return array{SubCategory, SubCategory}
     */
    private function projectCategoryPair(Project $project): array
    {
        $organizationId = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id();
        $globalCategory = Category::firstOrCreate(
            ['project_id' => null, 'name' => 'Common Expense'],
            ['type' => 'expense', 'finance_scope_id' => $organizationId],
        );
        $globalSubCategory = SubCategory::firstOrCreate(
            ['project_id' => null, 'category_id' => $globalCategory->id, 'name' => 'Common Sub'],
            ['finance_scope_id' => $organizationId],
        );
        $projectCategory = Category::firstOrCreate(
            ['project_id' => $project->id, 'name' => 'Project Expense '.$project->id],
            ['type' => 'expense', 'finance_scope_id' => $project->finance_scope_id],
        );
        $projectSubCategory = SubCategory::firstOrCreate(
            ['project_id' => $project->id, 'category_id' => $projectCategory->id, 'name' => 'Project Sub '.$project->id],
            ['finance_scope_id' => $project->finance_scope_id],
        );

        return [$globalSubCategory, $projectSubCategory];
    }

    /**
     * @param  list<string>  $extraPermissions
     */
    private function grantProjectTransactionsView(User $user, Project $project, array $extraPermissions = []): void
    {
        $permissions = collect(['transactions.view', ...$extraPermissions])
            ->push('projects.members.manage')
            ->unique()
            ->map(fn (string $name): Permission => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']))
            ->all();
        $role = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-role-'.$project->id.'-'.uniqid(),
            'guard_name' => 'web',
        ]);
        $role->syncPermissions($permissions);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        \App\Models\FinanceScopeMember::firstOrCreate(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id], ['status' => 'active']);
    }

    private function grantProjectCategory(User $user, Project $project, SubCategory $subCategory): void
    {
        $role = Role::query()->where('finance_scope_id', $project->finance_scope_id)->firstOrFail();
        RoleCategoryPermission::firstOrCreate(['role_id' => $role->id, 'sub_category_id' => $subCategory->id]);
    }

    private function grantGlobalTransactionsView(User $user): void
    {
        $permission = Permission::firstOrCreate(['name' => 'transactions.view', 'guard_name' => 'web']);
        $role = Role::create([
            'project_id' => null,
            'finance_scope_id' => null,
            'name' => 'global-role-'.uniqid(),
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permission);
        $user->roles()->attach($role->id, ['project_id' => 0, 'finance_scope_id' => 0]);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::firstOrCreate(['finance_scope_id' => $organization->id, 'user_id' => $user->id], ['status' => 'active']);
        $scopedRole = Role::create(['finance_scope_id' => $organization->id, 'name' => 'org-reader-'.uniqid(), 'guard_name' => 'web']);
        $scopedRole->givePermissionTo($permission);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $scopedRole->id);
    }

    private function grantSubCategoryScope(User $user, SubCategory $subCategory): void
    {
        $roles = $user->roles->concat(Role::query()->where('name', 'like', 'org-reader-%')->get())->unique('id');
        foreach ($roles as $role) {
            RoleCategoryPermission::firstOrCreate([
                'role_id' => $role->id,
                'category_id' => null,
                'sub_category_id' => $subCategory->id,
            ]);
        }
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
