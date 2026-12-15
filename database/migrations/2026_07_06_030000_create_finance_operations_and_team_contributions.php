<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_operations', function (Blueprint $table): void {
            $table->id();
            $table->string('type')->index();
            $table->string('status')->index();
            $table->string('reference')->nullable()->index();
            $table->uuid('idempotency_key')->nullable();
            $table->foreignId('initiated_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('rejected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->unique(['initiated_by_user_id', 'idempotency_key']);
        });

        Schema::create('finance_operation_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_operation_id')->constrained('finance_operations')->restrictOnDelete();
            $table->foreignId('transaction_id')->constrained('transactions')->restrictOnDelete();
            $table->string('role')->index();
            $table->timestamps();

            $table->unique(['finance_operation_id', 'transaction_id'], 'finance_operation_transaction_unique');
            $table->unique('transaction_id');
        });

        Schema::create('team_contributions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_operation_id')->unique()->constrained('finance_operations')->restrictOnDelete();
            $table->foreignId('finance_scope_id')->constrained('finance_scopes')->restrictOnDelete();
            $table->foreignId('contributor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('entry_mode')->index();
            $table->decimal('amount', 18, 3);
            $table->date('contributed_at');
            $table->timestamps();

            $table->index(['finance_scope_id', 'contributor_user_id']);
        });

        Schema::create('team_finance_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_scope_id')->unique()->constrained('finance_scopes')->restrictOnDelete();
            $table->foreignId('default_contribution_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('default_contribution_sub_category_id')->nullable()
                ->constrained('sub_categories', indexName: 'tfs_default_subcategory_fk')
                ->restrictOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_finance_settings');
        Schema::dropIfExists('team_contributions');
        Schema::dropIfExists('finance_operation_transactions');
        Schema::dropIfExists('finance_operations');
    }
};
