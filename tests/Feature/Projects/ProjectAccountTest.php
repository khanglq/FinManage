<?php

namespace Tests\Feature\Projects;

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

class ProjectAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_paused_project_accounts_remain_readable_but_cannot_be_created_updated_or_deleted(): void
    {
        $fixture = $this->projectAccountFixture(['accounts.view', 'accounts.create', 'accounts.update', 'accounts.delete']);
        $fixture['project']->update(['status' => 'paused']);
        $fixture['project']->financeScope->update(['status' => 'paused']);
        $base = '/projects/'.$fixture['project']->code.'/accounts';
        $this->actingAs($fixture['user'])->get($base)->assertOk();
        $this->post($base, [...$this->payload(), 'name' => 'Blocked paused account'])->assertNotFound();
        $this->put($base.'/'.$fixture['projectAccount']->id, [...$this->payload(), 'name' => 'Blocked account edit'])->assertNotFound();
        $this->delete($base.'/'.$fixture['projectAccount']->id)->assertNotFound();
        $this->assertDatabaseMissing('accounts', ['name' => 'Blocked paused account']);
        $this->assertDatabaseHas('accounts', ['id' => $fixture['projectAccount']->id, 'name' => 'Project Wallet', 'deleted_at' => null]);
    }

    public function test_project_account_write_rejects_a_stale_project_or_inactive_parent(): void
    {
        $fixture = $this->projectAccountFixture(['accounts.view', 'accounts.create']);
        $base = '/projects/'.$fixture['project']->code.'/accounts';
        $this->actingAs($fixture['user']);
        $fixture['project']->update(['status' => 'paused']);
        $this->post($base, [...$this->payload(), 'name' => 'Blocked project status'])->assertNotFound();
        $fixture['project']->update(['status' => 'active']);
        $fixture['project']->financeScope->update(['status' => 'paused']);
        $this->get($base)->assertInertia(fn (Assert $page) => $page->where('activeScope.writable', false));
        $this->post($base, [...$this->payload(), 'name' => 'Blocked scope status'])->assertNotFound();
        $fixture['project']->financeScope->update(['status' => 'active']);
        $fixture['project']->financeScope->parent->update(['status' => 'archived']);
        $this->get($base)->assertInertia(fn (Assert $page) => $page->where('activeScope.writable', false));
        $this->post($base, [...$this->payload(), 'name' => 'Blocked parent status'])->assertNotFound();
        $this->assertDatabaseMissing('accounts', ['name' => 'Blocked project status']);
        $this->assertDatabaseMissing('accounts', ['name' => 'Blocked scope status']);
        $this->assertDatabaseMissing('accounts', ['name' => 'Blocked parent status']);
    }

    public function test_project_account_creation_supplies_scope_without_model_inference(): void
    {
        $fixture = $this->projectAccountFixture(['accounts.create']);
        Account::withoutEvents(fn () => $this->actingAs($fixture['user'])
            ->post('/projects/'.$fixture['project']->code.'/accounts', [...$this->payload(), 'name' => 'Explicit Project Scope'])
            ->assertSessionHasNoErrors());

        $this->assertDatabaseHas('accounts', ['name' => 'Explicit Project Scope',
            'finance_scope_id' => $fixture['project']->finance_scope_id]);
    }

    public function test_project_account_index_excludes_parent_organization_account_even_with_old_permission(): void
    {
        $fixture = $this->projectAccountFixture(['accounts.view', 'accounts.global.use', 'accounts.balance.view', 'transactions.view']);
        $parent = \App\Models\FinanceScope::create([
            'type' => 'organization', 'name' => 'Parent Organization', 'code' => 'PARENT-ORG',
            'owner_user_id' => $fixture['user']->id, 'created_by_user_id' => $fixture['user']->id, 'status' => 'active',
        ]);
        $fixture['project']->financeScope->update(['parent_scope_id' => $parent->id]);
        $fixture['globalAccount']->forceFill(['finance_scope_id' => $parent->id])->save();

        $this->actingAs($fixture['user'])->get("/projects/{$fixture['project']->code}/accounts")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('accounts', 1)->where('accounts.0.name', 'Project Wallet'));
    }

    public function test_project_account_index_shows_only_project_accounts_with_old_global_permission(): void
    {
        $fixture = $this->projectAccountFixture(['accounts.view', 'accounts.global.use', 'accounts.balance.view', 'transactions.view']);

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/accounts")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Accounts')
                ->where('project.id', $fixture['project']->id)
                ->has('accounts', 1)
                ->where('accounts.0.name', 'Project Wallet')
                ->where('accounts.0.scope', 'project')
                ->where('accounts.0.current_balance', '400.000')
                ->where('accounts.0.transactions_count', 1));
    }

    public function test_project_account_index_hides_global_accounts_without_global_use_permission(): void
    {
        $fixture = $this->projectAccountFixture(['accounts.view']);

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/accounts")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Accounts')
                ->has('accounts', 1)
                ->where('accounts.0.name', 'Project Wallet'));
    }

    public function test_project_account_crud_uses_route_project_and_rejects_global_or_foreign_mutations(): void
    {
        $fixture = $this->projectAccountFixture([
            'accounts.create',
            'accounts.delete',
            'accounts.update',
            'accounts.view',
        ]);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/accounts", [
                ...$this->payload(),
                'name' => 'Created Project Wallet',
                'project_id' => $fixture['otherProject']->id,
            ])
            ->assertRedirect();

        $created = Account::where('name', 'Created Project Wallet')->firstOrFail();
        $this->assertSame($fixture['project']->id, (int) $created->project_id);

        $this->actingAs($fixture['user'])
            ->put("/projects/{$fixture['project']->code}/accounts/{$created->id}", [
                ...$this->payload(),
                'name' => 'Updated Project Wallet',
                'opening_balance' => '250.000',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('accounts', [
            'id' => $created->id,
            'project_id' => $fixture['project']->id,
            'name' => 'Updated Project Wallet',
            'opening_balance' => '250.000',
        ]);

        $this->actingAs($fixture['user'])
            ->put("/projects/{$fixture['project']->code}/accounts/{$fixture['globalAccount']->id}", [
                ...$this->payload(),
                'name' => 'Should Not Edit Global',
            ])
            ->assertNotFound();

        $this->actingAs($fixture['user'])
            ->delete("/projects/{$fixture['project']->code}/accounts/{$fixture['otherProjectAccount']->id}")
            ->assertNotFound();

        $this->actingAs($fixture['user'])
            ->delete("/projects/{$fixture['project']->code}/accounts/{$created->id}")
            ->assertRedirect();

        $this->assertSoftDeleted('accounts', ['id' => $created->id]);
    }

    /**
     * @param  list<string>  $permissions
     * @return array<string, mixed>
     */
    private function projectAccountFixture(array $permissions): array
    {
        $this->seed(PermissionSeeder::class);
        // Simulate an obsolete grant to verify it cannot cross scope boundaries.
        \App\Models\Permission::findOrCreate('accounts.global.use', 'web');

        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $otherProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $user = User::factory()->create();
        $role = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-account-role',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permissions);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);

        [, $commonSubCategory] = $this->categoryTree('Common');
        [, $projectSubCategory] = $this->categoryTree('Project', $project);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $commonSubCategory->id],
            ['type' => 'sub_category', 'id' => $projectSubCategory->id],
        ]);

        $globalAccount = Account::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'name' => 'Global Wallet',
            'opening_balance' => '9999.000',
        ]);
        $projectAccount = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
            'opening_balance' => '500.000',
        ]);
        $otherProjectAccount = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $otherProject->id,
            'finance_scope_id' => $otherProject->finance_scope_id,
            'name' => 'Other Project Wallet',
            'opening_balance' => '700.000',
        ]);

        $this->transaction($project, $globalAccount, 'Project global account expense', '150.000', $commonSubCategory);
        $this->transaction($project, $projectAccount, 'Project account expense', '100.000', null, $projectSubCategory);
        Transaction::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $globalAccount->finance_scope_id,
            'account_id' => $globalAccount->id,
            'sub_category_id' => $commonSubCategory->id,
            'global_sub_category_id' => $commonSubCategory->id,
            'type' => 'income',
            'status' => 'settled',
            'name' => 'Global-only income',
            'amount' => '1000.000',
            'transaction_date' => '2026-07-11',
        ]);

        return [
            'user' => $user,
            'project' => $project,
            'otherProject' => $otherProject,
            'globalAccount' => $globalAccount,
            'projectAccount' => $projectAccount,
            'otherProjectAccount' => $otherProjectAccount,
        ];
    }

    private function payload(): array
    {
        return [
            'name' => 'Project Wallet Payload',
            'account_number' => 'PROJECT-001',
            'opening_balance' => '0.000',
            'type' => 'cash',
            'currency' => 'VND',
            'description' => null,
            'is_active' => true,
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
            'name' => $name,
            'type' => 'expense',
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $category->finance_scope_id,
            'category_id' => $category->id,
            'name' => $name.' Sub',
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return [$category, $subCategory];
    }

    private function transaction(
        Project $project,
        Account $account,
        string $name,
        string $amount,
        ?SubCategory $commonSubCategory = null,
        ?SubCategory $projectSubCategory = null,
    ): Transaction {
        return Transaction::create([
            'created_by_user_id' => $account->created_by_user_id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $commonSubCategory?->id ?? $projectSubCategory?->id,
            'global_sub_category_id' => $commonSubCategory?->id,
            'project_sub_category_id' => $projectSubCategory?->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => '2026-07-10',
        ]);
    }
}
