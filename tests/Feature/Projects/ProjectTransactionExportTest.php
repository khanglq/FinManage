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

    public function test_project_export_waits_if_scope_is_already_changing(): void
    {
        $fixture = $this->fixture(['transactions.export']);
        $this->startProjectChange((int) $fixture['project']->finance_scope_id);
        $this->actingAs($fixture['user'])->getJson('/projects/'.$fixture['project']->code.'/transactions/export')
            ->assertStatus(409);
    }

    public function test_project_export_rechecks_scope_change_before_streaming(): void
    {
        $fixture = $this->fixture(['transactions.export']);
        $response = $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/transactions/export')->assertOk();
        $this->startProjectChange((int) $fixture['project']->finance_scope_id);
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('A changing project must not stream a partial export.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $inner = $exception->getInnerException();
            $this->assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpException::class, $inner);
            $this->assertSame(409, $inner->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    private function startProjectChange(int $scopeId): void
    {
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scopeId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scopeId)->update(['active_change_id' => $run]);
    }

    public function test_project_export_rechecks_membership_before_streaming(): void
    {
        $fixture = $this->fixture(['transactions.export']);
        $response = $this->actingAs($fixture['user'])
            ->get('/projects/'.$fixture['project']->code.'/transactions/export')->assertOk();
        \App\Models\FinanceScopeMember::query()
            ->where('finance_scope_id', $fixture['project']->finance_scope_id)
            ->where('user_id', $fixture['user']->id)->update(['status' => 'inactive']);

        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('An inactive project member must not receive the export.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpException::class, $exception->getInnerException());
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    public function test_project_export_rechecks_category_grants_before_streaming(): void
    {
        $fixture = $this->fixture(['transactions.export']);
        $response = $this->actingAs($fixture['user'])
            ->get('/projects/'.$fixture['project']->code.'/transactions/export')->assertOk();
        $role = Role::query()->where('name', 'project-transaction-exporter')->firstOrFail();
        \App\Models\RoleCategoryPermission::query()->where('role_id', $role->id)->delete();

        $this->assertStringNotContainsString('Allowed project only', $response->streamedContent());
    }

    public function test_project_export_rechecks_export_permission_before_streaming(): void
    {
        $fixture = $this->fixture(['transactions.export']);
        $response = $this->actingAs($fixture['user'])
            ->get('/projects/'.$fixture['project']->code.'/transactions/export')->assertOk();
        Role::query()->where('name', 'project-transaction-exporter')->firstOrFail()
            ->revokePermissionTo('transactions.export');

        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('A user whose export permission was revoked must not receive the export.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpException::class, $exception->getInnerException());
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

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
