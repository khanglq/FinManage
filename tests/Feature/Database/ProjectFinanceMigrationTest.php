<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProjectFinanceMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_finance_uses_exactly_one_consolidated_migration(): void
    {
        $expectedPath = database_path('migrations/2026_07_03_020000_create_projects_and_enable_project_finance.php');

        $projectFinanceMigrations = collect(glob(database_path('migrations/*project*finance*.php')) ?: [])
            ->map(fn (string $path): string => str_replace('\\', '/', $path))
            ->values()
            ->all();

        $this->assertFileExists($expectedPath);
        $this->assertSame([
            str_replace('\\', '/', $expectedPath),
        ], $projectFinanceMigrations);
    }

    public function test_project_finance_schema_contract_exists(): void
    {
        $this->assertTrue(config('permission.teams'));
        $this->assertSame('finance_scope_id', config('permission.column_names.team_foreign_key'));

        $this->assertTrue(Schema::hasTable('finance_scopes'));
        $this->assertTrue(Schema::hasTable('projects'));

        foreach ([
            'finance_scope_id',
            'created_by_user_id',
            'name',
            'code',
            'description',
            'status',
            'color',
            'starts_at',
            'ends_at',
            'is_active',
            'deleted_at',
        ] as $column) {
            $this->assertTrue(Schema::hasColumn('projects', $column), "Missing projects.{$column}");
        }

        foreach (['categories', 'sub_categories', 'accounts', 'transactions', 'budgets', 'goals'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'project_id'), "Missing {$table}.project_id");
        }

        foreach (['transactions', 'budgets'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'global_sub_category_id'));
            $this->assertTrue(Schema::hasColumn($table, 'sub_category_id'));
            $this->assertFalse(Schema::hasColumn($table, 'project_sub_category_id'));
        }

        $this->assertTrue(Schema::hasColumn('budgets', 'scope_key'));

        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'project_id'), "Missing {$table}.project_id");
            $this->assertTrue(Schema::hasColumn($table, 'finance_scope_id'), "Missing {$table}.finance_scope_id");
        }
    }

    public function test_fresh_global_finance_records_remain_outside_any_default_project(): void
    {
        $creator = User::factory()->create();
        $categoryId = DB::table('categories')->insertGetId([
            'project_id' => null,
            'name' => 'Expense',
            'type' => 'expense',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $subCategoryId = DB::table('sub_categories')->insertGetId([
            'project_id' => null,
            'category_id' => $categoryId,
            'name' => 'Office',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $accountId = DB::table('accounts')->insertGetId([
            'created_by_user_id' => $creator->id,
            'project_id' => null,
            'name' => 'Global Wallet',
            'opening_balance' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $transactionId = DB::table('transactions')->insertGetId([
            'created_by_user_id' => $creator->id,
            'project_id' => null,
            'account_id' => $accountId,
            'sub_category_id' => $subCategoryId,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Existing transaction',
            'amount' => 100,
            'transaction_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $periodStart = now()->startOfMonth()->toDateString();
        $budgetId = DB::table('budgets')->insertGetId([
            'created_by_user_id' => $creator->id,
            'project_id' => null,
            'sub_category_id' => $subCategoryId,
            'scope_key' => "project:0|global:{$subCategoryId}|project_category:0",
            'period_start' => $periodStart,
            'amount' => 1000,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $transaction = DB::table('transactions')->where('id', $transactionId)->first();
        $budget = DB::table('budgets')->where('id', $budgetId)->first();

        $this->assertSame($subCategoryId, (int) $transaction->sub_category_id);
        $this->assertNull($transaction->project_id);
        $this->assertSame($subCategoryId, (int) $budget->sub_category_id);
        $this->assertNull($budget->project_id);
        $this->assertSame(
            "project:0|global:{$subCategoryId}|project_category:0",
            $budget->scope_key,
        );
        $this->assertSame(0, DB::table('projects')->count());
    }

    public function test_existing_global_spatie_role_assignments_use_context_zero(): void
    {
        $user = User::factory()->create();
        $roleId = DB::table('roles')->insertGetId([
            'project_id' => null,
            'name' => 'auditor',
            'slug' => 'auditor',
            'guard_name' => 'web',
            'display_name' => 'Auditor',
            'is_system' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('model_has_roles')->insert([
            'role_id' => $roleId,
            'model_type' => User::class,
            'model_id' => $user->id,
        ]);

        $pivot = DB::table('model_has_roles')
            ->where('role_id', $roleId)
            ->where('model_id', $user->id)
            ->first();

        $this->assertSame(0, (int) $pivot->project_id);
        $this->assertSame(0, (int) $pivot->finance_scope_id);
    }

    public function test_database_restricts_hard_deleting_project_with_dependent_records(): void
    {
        $creator = User::factory()->create();
        $projectId = DB::table('projects')->insertGetId([
            'created_by_user_id' => $creator->id,
            'name' => 'Project A',
            'code' => 'PROJECT-A',
            'status' => 'active',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('accounts')->insert([
            'created_by_user_id' => $creator->id,
            'project_id' => $projectId,
            'name' => 'Project account',
            'opening_balance' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('projects')->where('id', $projectId)->delete();
    }
}
