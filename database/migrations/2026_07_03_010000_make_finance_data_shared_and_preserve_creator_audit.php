<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropIndex(['user_id', 'is_active']);
            $table->renameColumn('user_id', 'created_by_user_id');
        });
        Schema::table('accounts', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by_user_id')->nullable()->change();
            $table->foreign('created_by_user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['created_by_user_id', 'is_active']);
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropIndex(['user_id', 'transaction_date']);
            $table->renameColumn('user_id', 'created_by_user_id');
        });
        Schema::table('transactions', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by_user_id')->nullable()->change();
            $table->foreign('created_by_user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['created_by_user_id', 'transaction_date']);
        });

        Schema::table('budgets', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropUnique(['user_id', 'sub_category_id', 'period_start']);
            $table->renameColumn('user_id', 'created_by_user_id');
        });
        Schema::table('budgets', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by_user_id')->nullable()->change();
            $table->foreign('created_by_user_id')->references('id')->on('users')->nullOnDelete();
            $table->unique(['sub_category_id', 'period_start']);
        });

        Schema::table('goals', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->renameColumn('user_id', 'created_by_user_id');
        });
        Schema::table('goals', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by_user_id')->nullable()->change();
            $table->foreign('created_by_user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['transactions', 'budgets', 'goals'] as $table) {
            if (DB::table($table)->whereNull('created_by_user_id')->exists()) {
                throw new RuntimeException("Cannot restore required {$table}.user_id while creator audit is null.");
            }
        }

        Schema::table('goals', function (Blueprint $table): void {
            $table->dropForeign(['created_by_user_id']);
            $table->renameColumn('created_by_user_id', 'user_id');
        });
        Schema::table('goals', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::table('budgets', function (Blueprint $table): void {
            $table->dropForeign(['created_by_user_id']);
            $table->dropUnique(['sub_category_id', 'period_start']);
            $table->renameColumn('created_by_user_id', 'user_id');
        });
        Schema::table('budgets', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unique(['user_id', 'sub_category_id', 'period_start']);
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropForeign(['created_by_user_id']);
            $table->dropIndex(['created_by_user_id', 'transaction_date']);
            $table->renameColumn('created_by_user_id', 'user_id');
        });
        Schema::table('transactions', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['user_id', 'transaction_date']);
        });

        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropForeign(['created_by_user_id']);
            $table->dropIndex(['created_by_user_id', 'is_active']);
            $table->renameColumn('created_by_user_id', 'user_id');
        });
        Schema::table('accounts', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['user_id', 'is_active']);
        });
    }
};
