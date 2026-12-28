<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_settlement_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_scope_id')->constrained('finance_scopes')->cascadeOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('status')->default('draft')->index();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            if (! config('finmanage.fresh_period_schema_v2', false)) {
                $table->unique(
                    ['finance_scope_id', 'period_start', 'period_end'],
                    'team_settlement_batches_scope_period_unique',
                );
            }
            $table->index(
                ['finance_scope_id', 'status'],
                'team_settlement_batches_scope_status_index',
            );
        });

        Schema::create('team_member_settlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')->constrained('team_settlement_batches')->cascadeOnDelete();
            $table->foreignId('finance_scope_id')->constrained('finance_scopes')->cascadeOnDelete();
            $table->foreignId('member_user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('amount_due', 18, 3);
            $table->decimal('amount_paid', 18, 3)->default(0);
            $table->string('status')->default('open')->index();
            $table->timestamps();

            $table->unique(
                ['batch_id', 'member_user_id'],
                'team_member_settlements_batch_member_unique',
            );
            $table->index(
                ['finance_scope_id', 'member_user_id', 'status'],
                'team_member_settlements_scope_member_status_index',
            );
        });

        Schema::create('team_transaction_splits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transaction_id')->constrained('transactions')->restrictOnDelete();
            $table->foreignId('finance_scope_id')->constrained('finance_scopes')->cascadeOnDelete();
            $table->foreignId('member_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('team_member_settlement_id')
                ->nullable()
                ->constrained('team_member_settlements')
                ->nullOnDelete();
            $table->decimal('amount', 18, 3);
            $table->string('status')->default('pending')->index();
            $table->text('note')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['transaction_id', 'member_user_id'],
                'team_transaction_splits_transaction_member_unique',
            );
            $table->index(
                ['finance_scope_id', 'status'],
                'team_transaction_splits_scope_status_index',
            );
            $table->index(
                ['member_user_id', 'status'],
                'team_transaction_splits_member_status_index',
            );
        });

        Schema::create('team_settlement_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('settlement_id')->constrained('team_member_settlements')->cascadeOnDelete();
            $table->foreignId('finance_scope_id')->constrained('finance_scopes')->cascadeOnDelete();
            $table->foreignId('member_user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('amount', 18, 3);
            $table->foreignId('team_payment_transaction_id')->constrained('transactions')->restrictOnDelete();
            $table->foreignId('personal_transaction_id')->constrained('transactions')->restrictOnDelete();
            $table->string('status')->default('pending_confirmation')->index();
            $table->foreignId('initiated_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('rejected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(
                ['finance_scope_id', 'member_user_id', 'status'],
                'team_settlement_payments_scope_member_status_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_settlement_payments');
        Schema::dropIfExists('team_transaction_splits');
        Schema::dropIfExists('team_member_settlements');
        Schema::dropIfExists('team_settlement_batches');
    }
};
