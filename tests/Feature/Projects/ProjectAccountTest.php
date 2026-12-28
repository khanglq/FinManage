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

    public function test_project_import_template_waits_while_scope_is_changing(): void
    {
        $fixture = $this->projectAccountFixture(['transactions.import']);
        $scopeId = (int) $fixture['project']->finance_scope_id;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scopeId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scopeId)->update(['active_change_id' => $run]);
        $this->actingAs($fixture['user'])->getJson('/projects/'.$fixture['project']->code.'/transactions/import-template')->assertStatus(409);
    }

    public function test_project_import_template_rejects_unknown_timezone(): void
    {
        $fixture = $this->projectAccountFixture(['transactions.import']);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $fixture['project']->finance_scope_id)
            ->update(['business_timezone' => null]);
        $this->actingAs($fixture['user'])->getJson('/projects/'.$fixture['project']->code.'/transactions/import-template')->assertStatus(409);
    }

    public function test_project_import_template_uses_project_business_date(): void
    {
        \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-31 18:00:00', 'UTC'));
        try {
            $fixture = $this->projectAccountFixture(['transactions.import']);
            \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $fixture['project']->finance_scope_id)
                ->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
            $csv = $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/transactions/import-template')
                ->assertOk()->streamedContent();
            $this->assertStringContainsString('2027-01-01', $csv);
        } finally {
            \Carbon\CarbonImmutable::setTestNow();
        }
    }

    public function test_project_mapping_status_waits_when_parent_scope_is_changing(): void
    {
        $fixture = $this->projectAccountFixture(['reports.categories.view']);
        $parentId = (int) $fixture['project']->financeScope->parent_scope_id;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $parentId)
            ->update(['active_change_id' => $run, 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        $this->actingAs($fixture['user'])->getJson('/projects/'.$fixture['project']->code.'/mapping-status')->assertStatus(409);
    }

    public function test_project_reader_refreshes_shared_timezone_from_the_locked_scope(): void
    {
        $fixture = $this->projectAccountFixture(['accounts.view']);
        $scopeId = (int) $fixture['project']->finance_scope_id;
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scopeId)
            ->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $changed = false;
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$changed, $scopeId): void {
            if ($changed || ! str_contains(strtolower($query->sql), 'parent_scope_id')) return;
            $inReader = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains(
                fn ($frame): bool => ($frame['class'] ?? null) === \App\Http\Middleware\ReadProjectFinanceSnapshot::class
            );
            if (! $inReader) return;
            $changed = true;
            \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scopeId)
                ->update(['business_timezone' => 'America/Los_Angeles']);
        });

        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/accounts')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('activeScope.id', $scopeId)
                ->where('activeScope.businessTimezone', 'America/Los_Angeles')
                ->where('availableScopes.active.businessTimezone', 'America/Los_Angeles'));
        $this->assertTrue($changed);
    }

    public function test_project_finance_readers_remain_available_when_the_scope_is_stable(): void
    {
        $fixture = $this->projectAccountFixture([
            'dashboard.view', 'accounts.view', 'budgets.view', 'goals.view', 'transactions.view', 'reports.categories.view',
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $fixture['project']->financeScope->parent_scope_id)
            ->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $base = '/projects/'.$fixture['project']->code;
        $this->actingAs($fixture['user']);
        foreach (['', '/accounts', '/budgets', '/goals', '/transactions', '/reports', '/mapping-status'] as $path) {
            $this->get($base.$path)->assertOk();
        }
    }

    public function test_project_finance_readers_wait_while_the_project_scope_is_changing(): void
    {
        $fixture = $this->projectAccountFixture([
            'dashboard.view', 'accounts.view', 'budgets.view', 'goals.view', 'transactions.view', 'reports.categories.view',
        ]);
        $scopeId = (int) $fixture['project']->finance_scope_id;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scopeId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scopeId)->update(['active_change_id' => $run]);
        $base = '/projects/'.$fixture['project']->code;

        $this->actingAs($fixture['user']);
        foreach (['', '/accounts', '/budgets', '/goals', '/transactions', '/reports', '/mapping-status'] as $path) {
            $this->getJson($base.$path)->assertStatus(409);
        }
    }

    public function test_project_account_write_rechecks_revoked_permission_before_disclosing_parent_change(): void
    {
        $fixture = $this->projectAccountFixture(['accounts.create']);
        $db = \Illuminate\Support\Facades\DB::connection();
        $parentId = (int) $fixture['project']->financeScope->parent_scope_id;
        $run = $db->table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $db->table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);
        $roleId = (int) $db->table('model_has_roles')->where('finance_scope_id', $fixture['project']->finance_scope_id)
            ->where('model_id', $fixture['user']->id)->value('role_id');
        $permissionId = (int) $db->table('permissions')->where('name', 'accounts.create')->value('id');
        $revoked = false;
        $db->listen(function ($query) use (&$revoked, $db, $roleId, $permissionId): void {
            if ($revoked || ! str_contains(strtolower($query->sql), 'parent_scope_id')) return;
            $inFenceMiddleware = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains(
                fn ($frame): bool => ($frame['class'] ?? null) === \App\Http\Middleware\EnsureProjectFinanceWritable::class
            );
            if (! $inFenceMiddleware) return;
            $revoked = true;
            $db->table('role_has_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->delete();
        });

        $this->actingAs($fixture['user'])->postJson('/projects/'.$fixture['project']->code.'/accounts', $this->payload())
            ->assertForbidden();
        $this->assertTrue($revoked, 'The permission must be revoked after the route permission check.');
    }

    public function test_project_account_write_does_not_disclose_parent_change_without_permission(): void
    {
        $fixture = $this->projectAccountFixture([]);
        $parentId = (int) $fixture['project']->financeScope->parent_scope_id;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);

        $this->actingAs($fixture['user'])->postJson('/projects/'.$fixture['project']->code.'/accounts', $this->payload())
            ->assertForbidden();
    }

    public function test_project_account_write_waits_for_a_parent_scope_change(): void
    {
        $fixture = $this->projectAccountFixture(['accounts.create']);
        $parentId = (int) $fixture['project']->financeScope->parent_scope_id;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);

        $this->actingAs($fixture['user'])->postJson('/projects/'.$fixture['project']->code.'/accounts',
            [...$this->payload(), 'name' => 'Parent conversion must block'])->assertStatus(409);
        $this->assertDatabaseMissing('accounts', ['name' => 'Parent conversion must block']);
    }

    public function test_project_account_write_locks_scope_before_project_on_mysql(): void
    {
        if (\Illuminate\Support\Facades\DB::getDriverName() !== 'mysql') $this->markTestSkipped('Requires MySQL row locks.');
        $fixture = $this->projectAccountFixture(['accounts.create']);
        $locks = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$locks): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'for update') && (str_contains($sql, '`finance_scopes`') || str_contains($sql, '`projects`'))) {
                $locks[] = $sql;
            }
        });
        $this->actingAs($fixture['user'])->post('/projects/'.$fixture['project']->code.'/accounts',
            [...$this->payload(), 'name' => 'Lock order account'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotEmpty($locks);
        $this->assertStringContainsString('`finance_scopes`', $locks[0]);
    }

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
