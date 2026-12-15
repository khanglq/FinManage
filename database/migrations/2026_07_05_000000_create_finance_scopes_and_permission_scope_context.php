<?php

use App\Enums\FinanceScopeType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->createFinanceScopes();
        $this->addProjectScopeBridge();
        $this->backfillProjectScopes();
        $this->addSpatieScopeColumns();
        $this->backfillSpatieScopeColumns();
        $this->replaceSpatieIndexesForScopeContext();
        $this->forgetPermissionCache();
    }

    public function down(): void
    {
        $this->restoreSpatieIndexesForProjectContext();
        $this->dropSpatieScopeColumns();
        $this->dropProjectScopeBridge();
        Schema::dropIfExists('finance_scopes');
        $this->forgetPermissionCache();
    }

    private function createFinanceScopes(): void
    {
        Schema::create('finance_scopes', function (Blueprint $table): void {
            $table->id();
            $table->string('type')->index();
            $table->foreignId('parent_scope_id')->nullable()->constrained('finance_scopes')->nullOnDelete();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('code')->nullable()->index();
            $table->string('status')->default('active')->index();
            $table->json('metadata')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['type', 'status'], 'finance_scopes_type_status_index');
            $table->index(['owner_user_id', 'type'], 'finance_scopes_owner_type_index');
        });
    }

    private function addProjectScopeBridge(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->foreignId('finance_scope_id')
                ->nullable()
                ->after('id')
                ->constrained('finance_scopes')
                ->restrictOnDelete();
        });
    }

    private function backfillProjectScopes(): void
    {
        DB::table('projects')
            ->whereNull('finance_scope_id')
            ->orderBy('id')
            ->each(function (object $project): void {
                $now = now();
                $scopeId = DB::table('finance_scopes')->insertGetId([
                    'type' => FinanceScopeType::Project->value,
                    'parent_scope_id' => null,
                    'owner_user_id' => $project->created_by_user_id,
                    'created_by_user_id' => $project->created_by_user_id,
                    'name' => $project->name,
                    'code' => $project->code,
                    'status' => $project->status ?: 'active',
                    'metadata' => json_encode(['legacy_project_id' => $project->id]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('projects')
                    ->where('id', $project->id)
                    ->update([
                        'finance_scope_id' => $scopeId,
                        'updated_at' => $now,
                    ]);
            });
    }

    private function addSpatieScopeColumns(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->foreignId('finance_scope_id')
                ->nullable()
                ->after('project_id')
                ->constrained('finance_scopes')
                ->restrictOnDelete();
        });

        Schema::table('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('finance_scope_id')->default(0)->after('project_id');
            $table->index('finance_scope_id', 'model_has_permissions_finance_scope_id_index');
        });

        Schema::table('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('finance_scope_id')->default(0)->after('project_id');
            $table->index('finance_scope_id', 'model_has_roles_finance_scope_id_index');
        });
    }

    private function backfillSpatieScopeColumns(): void
    {
        DB::table('roles')
            ->whereNotNull('project_id')
            ->where('project_id', '>', 0)
            ->orderBy('id')
            ->each(function (object $role): void {
                $scopeId = DB::table('projects')->where('id', $role->project_id)->value('finance_scope_id');

                DB::table('roles')
                    ->where('id', $role->id)
                    ->update(['finance_scope_id' => $scopeId]);
            });

        foreach (['model_has_roles', 'model_has_permissions'] as $table) {
            DB::table($table)
                ->where('project_id', '>', 0)
                ->orderBy('project_id')
                ->each(function (object $pivot) use ($table): void {
                    $scopeId = DB::table('projects')->where('id', $pivot->project_id)->value('finance_scope_id');

                    DB::table($table)
                        ->where('project_id', $pivot->project_id)
                        ->where('model_type', $pivot->model_type)
                        ->where('model_id', $pivot->model_id)
                        ->update(['finance_scope_id' => $scopeId]);
                });
        }
    }

    private function replaceSpatieIndexesForScopeContext(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->dropUnique('roles_project_name_guard_name_unique');
            $table->unique(['finance_scope_id', 'name', 'guard_name'], 'roles_finance_scope_name_guard_name_unique');
        });

        Schema::table('model_has_permissions', function (Blueprint $table): void {
            $table->dropPrimary('model_has_permissions_permission_model_type_primary');
            $table->primary(
                ['finance_scope_id', 'permission_id', 'model_id', 'model_type'],
                'model_has_permissions_permission_model_type_primary',
            );
        });

        Schema::table('model_has_roles', function (Blueprint $table): void {
            $table->dropPrimary('model_has_roles_role_model_type_primary');
            $table->primary(
                ['finance_scope_id', 'role_id', 'model_id', 'model_type'],
                'model_has_roles_role_model_type_primary',
            );
        });
    }

    private function restoreSpatieIndexesForProjectContext(): void
    {
        Schema::table('model_has_roles', function (Blueprint $table): void {
            $table->dropPrimary('model_has_roles_role_model_type_primary');
            $table->primary(
                ['project_id', 'role_id', 'model_id', 'model_type'],
                'model_has_roles_role_model_type_primary',
            );
        });

        Schema::table('model_has_permissions', function (Blueprint $table): void {
            $table->dropPrimary('model_has_permissions_permission_model_type_primary');
            $table->primary(
                ['project_id', 'permission_id', 'model_id', 'model_type'],
                'model_has_permissions_permission_model_type_primary',
            );
        });

        Schema::table('roles', function (Blueprint $table): void {
            $table->dropUnique('roles_finance_scope_name_guard_name_unique');
            $table->unique(['project_id', 'name', 'guard_name'], 'roles_project_name_guard_name_unique');
        });
    }

    private function dropSpatieScopeColumns(): void
    {
        Schema::table('model_has_roles', function (Blueprint $table): void {
            $table->dropIndex('model_has_roles_finance_scope_id_index');
            $table->dropColumn('finance_scope_id');
        });

        Schema::table('model_has_permissions', function (Blueprint $table): void {
            $table->dropIndex('model_has_permissions_finance_scope_id_index');
            $table->dropColumn('finance_scope_id');
        });

        Schema::table('roles', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('finance_scope_id');
        });
    }

    private function dropProjectScopeBridge(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('finance_scope_id');
        });
    }

    private function forgetPermissionCache(): void
    {
        app('cache')
            ->store(config('permission.cache.store') !== 'default' ? config('permission.cache.store') : null)
            ->forget(config('permission.cache.key'));
    }
};
