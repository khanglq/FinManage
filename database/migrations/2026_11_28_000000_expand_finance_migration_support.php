<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_scopes', function (Blueprint $table): void {
            $table->string('business_timezone', 64)->nullable();
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->string('currency_snapshot', 3)->nullable();
        });

        Schema::table('team_settlement_batches', function (Blueprint $table): void {
            $table->string('currency', 3)->nullable();
        });

        Schema::table('team_settlement_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('finance_operation_id')->nullable()->index();
        });

        Schema::create('migration_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('run_key')->unique();
            $table->string('run_type')->default('migration');
            $table->string('status')->index();
            $table->string('rule_version', 64);
            $table->string('source_snapshot')->nullable();
            $table->string('watermark')->nullable();
            $table->string('checkpoint')->nullable();
            $table->timestamps();
        });

        Schema::create('migration_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('migration_run_id')->constrained('migration_runs')->restrictOnDelete();
            $table->string('source_table', 100);
            $table->string('source_key', 100);
            $table->string('rule_version', 64);
            $table->string('target_scope_key', 100)->default('');
            $table->string('target_table', 100)->nullable();
            $table->string('target_key', 100)->nullable();
            $table->string('source_fingerprint', 64)->nullable();
            $table->string('status')->index();
            $table->timestamps();

            $table->unique(
                ['migration_run_id', 'source_table', 'source_key', 'rule_version', 'target_scope_key'],
                'migration_items_source_unique',
            );
        });

        Schema::create('migration_exceptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('migration_run_id')->constrained('migration_runs')->restrictOnDelete();
            $table->foreignId('migration_item_id')->nullable()->constrained('migration_items')->restrictOnDelete();
            $table->string('code', 100)->index();
            $table->string('status')->index();
            $table->text('details')->nullable();
            $table->timestamps();
            $table->unique(['migration_run_id', 'migration_item_id', 'code'], 'migration_exceptions_item_code_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_exceptions');
        Schema::dropIfExists('migration_items');
        Schema::dropIfExists('migration_runs');

        Schema::table('team_settlement_payments', function (Blueprint $table): void {
            $table->dropIndex(['finance_operation_id']);
            $table->dropColumn('finance_operation_id');
        });

        Schema::table('team_settlement_batches', function (Blueprint $table): void {
            $table->dropColumn('currency');
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropColumn('currency_snapshot');
        });

        Schema::table('finance_scopes', function (Blueprint $table): void {
            $table->dropColumn('business_timezone');
        });
    }
};
