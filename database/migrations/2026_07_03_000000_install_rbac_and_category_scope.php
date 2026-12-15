<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            if (! Schema::hasColumn('roles', 'guard_name')) {
                $table->string('guard_name')->default('web')->after('slug');
            }

            if (! Schema::hasColumn('roles', 'display_name')) {
                $table->string('display_name')->nullable()->after('name');
            }

            if (! Schema::hasColumn('roles', 'description')) {
                $table->text('description')->nullable()->after('display_name');
            }

            if (! Schema::hasColumn('roles', 'is_system')) {
                $table->boolean('is_system')->default(false)->after('description');
            }
        });

        DB::table('roles')->orderBy('id')->each(function (object $role): void {
            DB::table('roles')
                ->where('id', $role->id)
                ->update([
                    'display_name' => $role->display_name ?: $role->name,
                    'name' => $role->slug,
                    'guard_name' => $role->guard_name ?: 'web',
                    'is_system' => in_array($role->slug, ['admin', 'user'], true),
                ]);
        });

        Schema::table('roles', function (Blueprint $table): void {
            $table->unique(['name', 'guard_name'], 'roles_name_guard_name_unique');
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();

            $table->unique(['name', 'guard_name']);
        });

        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');

            $table->index(['model_id', 'model_type'], 'model_has_permissions_model_id_model_type_index');
            $table->foreign('permission_id')->references('id')->on('permissions')->cascadeOnDelete();
            $table->primary(['permission_id', 'model_id', 'model_type'], 'model_has_permissions_permission_model_type_primary');
        });

        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');

            $table->index(['model_id', 'model_type'], 'model_has_roles_model_id_model_type_index');
            $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
            $table->primary(['role_id', 'model_id', 'model_type'], 'model_has_roles_role_model_type_primary');
        });

        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');

            $table->foreign('permission_id')->references('id')->on('permissions')->cascadeOnDelete();
            $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
            $table->primary(['permission_id', 'role_id'], 'role_has_permissions_permission_id_role_id_primary');
        });

        if (Schema::hasTable('role_user')) {
            DB::table('role_user')
                ->select(['role_id', 'user_id'])
                ->orderBy('role_id')
                ->orderBy('user_id')
                ->each(function (object $pivot): void {
                    DB::table('model_has_roles')->updateOrInsert([
                        'role_id' => $pivot->role_id,
                        'model_type' => User::class,
                        'model_id' => $pivot->user_id,
                    ]);
                });
        }

        Schema::table('sub_categories', function (Blueprint $table): void {
            $table->foreignId('parent_id')
                ->nullable()
                ->after('category_id')
                ->constrained('sub_categories')
                ->nullOnDelete();
            $table->unsignedTinyInteger('depth')->default(1)->after('parent_id');
            $table->string('path')->nullable()->after('depth');

            $table->index(['category_id', 'parent_id'], 'sub_categories_category_parent_index');
            $table->index(['category_id', 'depth'], 'sub_categories_category_depth_index');
            $table->index('path', 'sub_categories_path_index');
        });

        DB::table('sub_categories')
            ->orderBy('id')
            ->each(function (object $subCategory): void {
                DB::table('sub_categories')
                    ->where('id', $subCategory->id)
                    ->update([
                        'depth' => 1,
                        'path' => '/'.$subCategory->id.'/',
                    ]);
            });

        Schema::create('role_category_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->cascadeOnDelete();
            $table->foreignId('sub_category_id')->nullable()->constrained('sub_categories')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['role_id', 'category_id'], 'role_category_permissions_role_category_unique');
            $table->unique(['role_id', 'sub_category_id'], 'role_category_permissions_role_sub_category_unique');
            $table->index(['role_id', 'category_id', 'sub_category_id'], 'role_category_permissions_scope_index');
        });

        app('cache')
            ->store(config('permission.cache.store') !== 'default' ? config('permission.cache.store') : null)
            ->forget(config('permission.cache.key'));
    }

    public function down(): void
    {
        Schema::dropIfExists('role_category_permissions');

        Schema::table('sub_categories', function (Blueprint $table): void {
            $table->dropIndex('sub_categories_path_index');
            $table->dropIndex('sub_categories_category_depth_index');
            $table->dropIndex('sub_categories_category_parent_index');
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn(['depth', 'path']);
        });

        Schema::dropIfExists('role_has_permissions');
        Schema::dropIfExists('model_has_roles');
        Schema::dropIfExists('model_has_permissions');
        Schema::dropIfExists('permissions');

        Schema::table('roles', function (Blueprint $table): void {
            if (Schema::hasColumn('roles', 'guard_name')) {
                $table->dropUnique('roles_name_guard_name_unique');
                $table->dropColumn('guard_name');
            }

            if (Schema::hasColumn('roles', 'display_name')) {
                $table->dropColumn('display_name');
            }

            if (Schema::hasColumn('roles', 'description')) {
                $table->dropColumn('description');
            }

            if (Schema::hasColumn('roles', 'is_system')) {
                $table->dropColumn('is_system');
            }
        });
    }
};
