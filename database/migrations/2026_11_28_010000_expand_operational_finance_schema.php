<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->timestamp('currency_locked_at')->nullable();
        });
        Schema::table('budgets', function (Blueprint $table): void {
            $table->string('currency_snapshot', 3)->nullable();
        });
        Schema::table('transaction_category_overrides', function (Blueprint $table): void {
            $table->text('reason')->nullable();
        });
        Schema::table('migration_runs', function (Blueprint $table): void {
            $table->string('config_digest', 64)->nullable();
            $table->unsignedBigInteger('started_by_user_id')->nullable();
        });
        Schema::table('migration_items', function (Blueprint $table): void {
            $table->json('before_data')->nullable();
            $table->json('after_data')->nullable();
        });
        Schema::table('migration_exceptions', function (Blueprint $table): void {
            $table->unsignedBigInteger('resolved_by_user_id')->nullable();
            $table->timestamp('resolved_at')->nullable();
        });

        Schema::create('support_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_scope_id')->constrained('finance_scopes')->restrictOnDelete();
            $table->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('support_user_id')->constrained('users')->restrictOnDelete();
            $table->string('request_reference');
            $table->string('token_hash', 64)->unique();
            $table->json('allowed_actions');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('support_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_grant_id')->constrained('support_grants')->restrictOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('action');
            $table->string('resource_type')->nullable();
            $table->string('resource_key')->nullable();
            $table->string('result');
            $table->timestamp('occurred_at');
            $table->timestamps();
        });

        Schema::create('settlement_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_member_settlement_id')->constrained('team_member_settlements', indexName: 'settlement_adjustment_debt_fk')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('amount', 18, 3);
            $table->text('reason');
            $table->string('idempotency_key', 100);
            $table->timestamps();
            $table->unique(['team_member_settlement_id', 'idempotency_key'], 'settlement_adjustment_key_unique');
        });

        Schema::create('goal_progress_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('goal_id')->constrained('goals')->restrictOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('amount', 18, 3);
            $table->date('recorded_on');
            $table->string('idempotency_key', 100);
            $table->timestamps();
            $table->unique(['goal_id', 'idempotency_key'], 'goal_progress_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goal_progress_history');
        Schema::dropIfExists('settlement_adjustments');
        Schema::dropIfExists('support_audit_events');
        Schema::dropIfExists('support_grants');
        Schema::table('migration_exceptions', function (Blueprint $table): void {
            $table->dropColumn(['resolved_by_user_id', 'resolved_at']);
        });
        Schema::table('migration_items', function (Blueprint $table): void {
            $table->dropColumn(['before_data', 'after_data']);
        });
        Schema::table('migration_runs', function (Blueprint $table): void {
            $table->dropColumn(['config_digest', 'started_by_user_id']);
        });
        Schema::table('transaction_category_overrides', function (Blueprint $table): void {
            $table->dropColumn('reason');
        });
        Schema::table('budgets', function (Blueprint $table): void {
            $table->dropColumn('currency_snapshot');
        });
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn('currency_locked_at');
        });
    }
};
