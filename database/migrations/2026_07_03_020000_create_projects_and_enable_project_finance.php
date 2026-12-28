<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->preflight();
        if (config('finmanage.fresh_period_schema_v2', false)) {
            foreach (['users', 'accounts', 'transactions', 'categories', 'sub_categories', 'budgets', 'goals'] as $table) {
                if (Schema::hasTable($table) && DB::table($table)->exists()) {
                    throw new RuntimeException("Fresh period schema mode requires an empty {$table} table.");
                }
            }
        }
        $this->createProjects();
        $this->addBusinessContextColumns();
        $this->backfillCategoryDimensions();
        $this->addBudgetScopeKey();
        $this->enableSpatieTeams();
        $this->addIndexesAndConstraints();
    }

    public function down(): void
    {
        $this->guardRollbackWithoutProjectOwnedData();
        $this->dropIndexesAndConstraints();
        $this->disableSpatieTeams();
        $this->dropBudgetScopeKey();
        $this->dropBusinessContextColumns();
        Schema::dropIfExists('projects');
    }

    private function preflight(): void
    {
        foreach ([
            'roles',
            'model_has_roles',
            'model_has_permissions',
            'accounts',
            'categories',
            'sub_categories',
            'transactions',
            'budgets',
            'goals',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Project finance migration requires existing {$table} table.");
            }
        }

        foreach (['transactions', 'budgets'] as $table) {
            if (! Schema::hasColumn($table, 'sub_category_id')) {
                throw new RuntimeException("Project finance migration requires {$table}.sub_category_id compatibility column.");
            }
        }
    }

    private function createProjects(): void
    {
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('code')->unique();
            $table->text('description')->nullable();
            $table->string('status')->default('active')->index();
            $table->string('color')->nullable();
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['status', 'is_active'], 'projects_status_active_index');
            $table->index(['created_by_user_id', 'is_active'], 'projects_creator_active_index');
        });
    }

    private function addBusinessContextColumns(): void
    {
        $this->addNullableProjectForeignId('categories');
        $this->addNullableProjectForeignId('sub_categories');
        $this->addNullableProjectForeignId('accounts');
        $this->addNullableProjectForeignId('transactions');
        $this->addNullableProjectForeignId('budgets');
        $this->addNullableProjectForeignId('goals');

        Schema::table('transactions', function (Blueprint $table): void {
            $table->foreignId('global_sub_category_id')
                ->nullable()
                ->after('sub_category_id')
                ->constrained('sub_categories')
                ->restrictOnDelete();
            $table->foreignId('project_sub_category_id')
                ->nullable()
                ->after('global_sub_category_id')
                ->constrained('sub_categories')
                ->restrictOnDelete();
        });

        Schema::table('budgets', function (Blueprint $table): void {
            $table->foreignId('global_sub_category_id')
                ->nullable()
                ->after('sub_category_id')
                ->constrained('sub_categories')
                ->restrictOnDelete();
            $table->foreignId('project_sub_category_id')
                ->nullable()
                ->after('global_sub_category_id')
                ->constrained('sub_categories')
                ->restrictOnDelete();
        });
    }

    private function backfillCategoryDimensions(): void
    {
        DB::table('transactions')
            ->whereNull('global_sub_category_id')
            ->update(['global_sub_category_id' => DB::raw('sub_category_id')]);

        DB::table('budgets')
            ->whereNull('global_sub_category_id')
            ->update(['global_sub_category_id' => DB::raw('sub_category_id')]);
    }

    private function addBudgetScopeKey(): void
    {
        Schema::table('budgets', function (Blueprint $table): void {
            $table->string('scope_key')->nullable()->after('project_sub_category_id');
        });

        DB::table('budgets')
            ->whereNull('scope_key')
            ->orderBy('id')
            ->each(function (object $budget): void {
                DB::table('budgets')
                    ->where('id', $budget->id)
                    ->update([
                        'scope_key' => $this->budgetScopeKey(
                            $budget->project_id,
                            $budget->global_sub_category_id,
                            $budget->project_sub_category_id,
                        ),
                    ]);
            });
    }

    private function enableSpatieTeams(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('project_id')->nullable()->after('id');
            $table->index('project_id', 'roles_project_id_index');
        });

        $this->replaceRolesUniqueIndexForTeams();

        Schema::table('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('project_id')->default(0)->after('permission_id');
            $table->index('project_id', 'model_has_permissions_project_id_index');
        });
        $this->replaceModelHasPermissionsPrimaryForTeams();

        Schema::table('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('project_id')->default(0)->after('role_id');
            $table->index('project_id', 'model_has_roles_project_id_index');
        });
        $this->replaceModelHasRolesPrimaryForTeams();
    }

    private function addIndexesAndConstraints(): void
    {
        Schema::table('categories', function (Blueprint $table): void {
            $table->index(['project_id', 'type', 'is_active'], 'categories_project_type_active_index');
            $table->index(['project_id', 'sort_order'], 'categories_project_sort_index');
        });

        Schema::table('sub_categories', function (Blueprint $table): void {
            $table->index(['project_id', 'category_id', 'parent_id'], 'sub_categories_project_category_parent_index');
            $table->index(['project_id', 'category_id', 'depth'], 'sub_categories_project_category_depth_index');
            $table->index(['project_id', 'path'], 'sub_categories_project_path_index');
        });

        Schema::table('accounts', function (Blueprint $table): void {
            $table->index(['project_id', 'is_active'], 'accounts_project_active_index');
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->index(['project_id', 'transaction_date'], 'transactions_project_date_index');
            $table->index(['project_id', 'type', 'transaction_date'], 'transactions_project_type_date_index');
            $table->index(['global_sub_category_id', 'transaction_date'], 'transactions_global_sub_category_date_index');
            $table->index(['project_sub_category_id', 'transaction_date'], 'transactions_project_sub_category_date_index');
        });

        if (DB::getDriverName() === 'mysql') {
            Schema::table('budgets', function (Blueprint $table): void {
                $table->index('sub_category_id', 'budgets_subcategory_fk_idx');
            });
        }

        Schema::table('budgets', function (Blueprint $table): void {
            $table->dropUnique(['sub_category_id', 'period_start']);
            $table->index(['project_id', 'period_start'], 'budgets_project_period_index');
            if (! config('finmanage.fresh_period_schema_v2', false)) {
                $table->unique(['period_start', 'scope_key'], 'budgets_period_scope_key_unique');
            }
        });

        Schema::table('goals', function (Blueprint $table): void {
            $table->index(['project_id', 'status'], 'goals_project_status_index');
        });
    }

    private function guardRollbackWithoutProjectOwnedData(): void
    {
        foreach (['categories', 'sub_categories', 'accounts', 'transactions', 'budgets', 'goals'] as $table) {
            if (Schema::hasColumn($table, 'project_id') && DB::table($table)->whereNotNull('project_id')->exists()) {
                throw new RuntimeException("Cannot rollback project finance migration while {$table} has project-owned data.");
            }
        }

        if (Schema::hasColumn('roles', 'project_id') && DB::table('roles')->whereNotNull('project_id')->exists()) {
            throw new RuntimeException('Cannot rollback project finance migration while project roles exist.');
        }

        foreach (['model_has_roles', 'model_has_permissions'] as $table) {
            if (Schema::hasColumn($table, 'project_id') && DB::table($table)->where('project_id', '>', 0)->exists()) {
                throw new RuntimeException("Cannot rollback project finance migration while {$table} has project context rows.");
            }
        }
    }

    private function dropIndexesAndConstraints(): void
    {
        Schema::table('goals', function (Blueprint $table): void {
            $table->dropIndex('goals_project_status_index');
        });

        $hasLegacyBudgetIndex = collect(Schema::getIndexes('budgets'))
            ->contains(fn (array $index): bool => $index['name'] === 'budgets_period_scope_key_unique');
        Schema::table('budgets', function (Blueprint $table) use ($hasLegacyBudgetIndex): void {
            if ($hasLegacyBudgetIndex) $table->dropUnique('budgets_period_scope_key_unique');
            $table->dropIndex('budgets_project_period_index');
            $table->unique(['sub_category_id', 'period_start']);
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropIndex('transactions_project_sub_category_date_index');
            $table->dropIndex('transactions_global_sub_category_date_index');
            $table->dropIndex('transactions_project_type_date_index');
            $table->dropIndex('transactions_project_date_index');
        });

        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropIndex('accounts_project_active_index');
        });

        Schema::table('sub_categories', function (Blueprint $table): void {
            $table->dropIndex('sub_categories_project_path_index');
            $table->dropIndex('sub_categories_project_category_depth_index');
            $table->dropIndex('sub_categories_project_category_parent_index');
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->dropIndex('categories_project_sort_index');
            $table->dropIndex('categories_project_type_active_index');
        });
    }

    private function disableSpatieTeams(): void
    {
        $this->restoreModelHasRolesPrimaryWithoutTeams();
        Schema::table('model_has_roles', function (Blueprint $table): void {
            $table->dropIndex('model_has_roles_project_id_index');
            $table->dropColumn('project_id');
        });

        $this->restoreModelHasPermissionsPrimaryWithoutTeams();
        Schema::table('model_has_permissions', function (Blueprint $table): void {
            $table->dropIndex('model_has_permissions_project_id_index');
            $table->dropColumn('project_id');
        });

        Schema::table('roles', function (Blueprint $table): void {
            $table->dropUnique('roles_project_name_guard_name_unique');
            $table->unique(['name', 'guard_name'], 'roles_name_guard_name_unique');
            $table->dropIndex('roles_project_id_index');
            $table->dropColumn('project_id');
        });
    }

    private function dropBudgetScopeKey(): void
    {
        Schema::table('budgets', function (Blueprint $table): void {
            $table->dropColumn('scope_key');
        });
    }

    private function dropBusinessContextColumns(): void
    {
        Schema::table('budgets', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('project_sub_category_id');
            $table->dropConstrainedForeignId('global_sub_category_id');
        });
        $this->dropProjectForeignId('goals');
        $this->dropProjectForeignId('budgets');

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('project_sub_category_id');
            $table->dropConstrainedForeignId('global_sub_category_id');
        });
        $this->dropProjectForeignId('transactions');
        $this->dropProjectForeignId('accounts');
        $this->dropProjectForeignId('sub_categories');
        $this->dropProjectForeignId('categories');
    }

    private function addNullableProjectForeignId(string $tableName): void
    {
        Schema::table($tableName, function (Blueprint $table): void {
            $table->foreignId('project_id')
                ->nullable()
                ->after('id')
                ->constrained('projects')
                ->restrictOnDelete();
        });
    }

    private function dropProjectForeignId(string $tableName): void
    {
        Schema::table($tableName, function (Blueprint $table): void {
            $table->dropConstrainedForeignId('project_id');
        });
    }

    private function replaceRolesUniqueIndexForTeams(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->dropUnique('roles_name_guard_name_unique');
            $table->unique(['project_id', 'name', 'guard_name'], 'roles_project_name_guard_name_unique');
        });
    }

    private function replaceModelHasPermissionsPrimaryForTeams(): void
    {
        if (DB::getDriverName() === 'mysql') {
            Schema::table('model_has_permissions', function (Blueprint $table): void {
                $table->index('permission_id', 'mhp_permission_fk_idx');
            });
        }

        Schema::table('model_has_permissions', function (Blueprint $table): void {
            $table->dropPrimary('model_has_permissions_permission_model_type_primary');
            $table->primary(
                ['project_id', 'permission_id', 'model_id', 'model_type'],
                'model_has_permissions_permission_model_type_primary',
            );
        });
    }

    private function replaceModelHasRolesPrimaryForTeams(): void
    {
        if (DB::getDriverName() === 'mysql') {
            Schema::table('model_has_roles', function (Blueprint $table): void {
                $table->index('role_id', 'mhr_role_fk_idx');
            });
        }

        Schema::table('model_has_roles', function (Blueprint $table): void {
            $table->dropPrimary('model_has_roles_role_model_type_primary');
            $table->primary(
                ['project_id', 'role_id', 'model_id', 'model_type'],
                'model_has_roles_role_model_type_primary',
            );
        });
    }

    private function restoreModelHasPermissionsPrimaryWithoutTeams(): void
    {
        Schema::table('model_has_permissions', function (Blueprint $table): void {
            $table->dropPrimary('model_has_permissions_permission_model_type_primary');
            $table->primary(
                ['permission_id', 'model_id', 'model_type'],
                'model_has_permissions_permission_model_type_primary',
            );
        });
    }

    private function restoreModelHasRolesPrimaryWithoutTeams(): void
    {
        Schema::table('model_has_roles', function (Blueprint $table): void {
            $table->dropPrimary('model_has_roles_role_model_type_primary');
            $table->primary(
                ['role_id', 'model_id', 'model_type'],
                'model_has_roles_role_model_type_primary',
            );
        });
    }

    private function budgetScopeKey(?int $projectId, ?int $globalSubCategoryId, ?int $projectSubCategoryId): string
    {
        return sprintf(
            'project:%d|global:%d|project_category:%d',
            $projectId ?? 0,
            $globalSubCategoryId ?? 0,
            $projectSubCategoryId ?? 0,
        );
    }
};
