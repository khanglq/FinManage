<?php

namespace Tests\Feature\Projects;

use App\Models\Account;
use App\Models\Category;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ProjectTransactionImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_project_import_route_is_unavailable(): void
    {
        $fixture = $this->fixture(['transactions.import']);
        $csv = $this->csv([
            [$fixture['projectAccount']->id, $fixture['commonSub']->id, '', 'expense', 'Imported common only', '100.000', '2026-07-10', '', '', ''],
            [$fixture['projectAccount']->id, '', $fixture['projectSub']->id, 'expense', 'Imported project only', '200.000', '2026-07-10', '', '', ''],
            [$fixture['projectAccount']->id, $fixture['commonSub']->id, $fixture['projectSub']->id, 'expense', 'Imported dual', '300.000', '2026-07-10', '', '', ''],
        ]);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions/import", [
                'csvfile' => UploadedFile::fake()->createWithContent('project-transactions.csv', $csv),
            ])
            ->assertStatus(405);

        foreach (['Imported common only', 'Imported project only', 'Imported dual'] as $name) {
            $this->assertDatabaseMissing('transactions', ['name' => $name]);
        }
    }

    public function test_legacy_project_import_never_partially_writes_invalid_batch(): void
    {
        $fixture = $this->fixture(['transactions.import']);
        $csv = $this->csv([
            [$fixture['projectAccount']->id, $fixture['commonSub']->id, '', 'expense', 'Valid partial import', '100.000', '2026-07-10', '', '', ''],
            [$fixture['projectAccount']->id, '', $fixture['otherProjectSub']->id, 'expense', 'Invalid other project category', '200.000', '2026-07-10', '', '', ''],
            [$fixture['projectAccount']->id, '', '', 'expense', 'Invalid missing categories', '300.000', '2026-07-10', '', '', ''],
        ]);

        $response = $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions/import", [
                'csvfile' => UploadedFile::fake()->createWithContent('project-transactions.csv', $csv),
            ]);

        $response->assertStatus(405);
        $this->assertDatabaseMissing('transactions', ['name' => 'Valid partial import']);
        $this->assertDatabaseMissing('transactions', ['name' => 'Invalid other project category']);
        $this->assertDatabaseMissing('transactions', ['name' => 'Invalid missing categories']);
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
            'name' => 'project-transaction-importer',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permissions);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);

        [, $commonSub] = $this->categoryTree('Common');
        [, $projectSub] = $this->categoryTree('Project', $project);
        [, $otherProjectSub] = $this->categoryTree('Other Project', $otherProject);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $commonSub->id],
            ['type' => 'sub_category', 'id' => $projectSub->id],
        ]);

        $projectAccount = Account::create(['created_by_user_id' => $user->id, 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'Project Wallet']);

        return [
            'user' => $user,
            'project' => $project,
            'projectAccount' => $projectAccount,
            'commonSub' => $commonSub,
            'projectSub' => $projectSub,
            'otherProjectSub' => $otherProjectSub,
        ];
    }

    /**
     * @param  list<list<mixed>>  $rows
     */
    private function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'rb+');
        fputcsv($handle, [
            'account_id',
            'global_sub_category_id',
            'sub_category_id',
            'type',
            'name',
            'amount',
            'transaction_date',
            'due_date',
            'reference',
            'description',
        ]);

        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }

        rewind($handle);

        return stream_get_contents($handle);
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
}
