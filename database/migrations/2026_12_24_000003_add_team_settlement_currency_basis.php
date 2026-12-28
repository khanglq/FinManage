<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_settlement_currency_bases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('settlement_id')->constrained('team_member_settlements')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('previous_basis_id')->nullable()->constrained('team_settlement_currency_bases', indexName: 'team_currency_basis_previous_fk')->restrictOnDelete();
            $table->foreignId('team_scope_id')->constrained('finance_scopes')->restrictOnDelete();
            $table->foreignId('personal_scope_id')->nullable()->constrained('finance_scopes')->restrictOnDelete();
            $table->char('source_currency', 3);
            // Exact decimal or rational text avoids SQLite floating-point loss.
            $table->text('source_remaining');
            $table->char('team_currency', 3);
            $table->decimal('team_remaining', 18, 3);
            $table->char('personal_currency', 3)->nullable();
            $table->decimal('personal_remaining', 18, 3)->nullable();
            $table->foreignId('migration_run_id')->nullable()->constrained('migration_runs')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->json('source_evidence');
            $table->timestamps();
            $table->unique(['settlement_id', 'version'], 'team_settlement_currency_basis_version_unique');
            $table->unique('previous_basis_id', 'team_settlement_currency_basis_previous_unique');
        });

        Schema::create('team_settlement_currency_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_id')->constrained('team_settlement_payments')->restrictOnDelete();
            $table->foreignId('basis_id')->constrained('team_settlement_currency_bases')->restrictOnDelete();
            $table->text('source_paid_before');
            $table->text('source_paid_after');
            $table->decimal('team_amount', 18, 3);
            $table->decimal('personal_amount', 18, 3);
            $table->timestamps();
            // A pending payment can carry a new allocation in each successive basis.
            $table->unique(['payment_id', 'basis_id'], 'team_settlement_currency_allocation_payment_basis_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Currency obligation history requires a verified restore; it cannot be discarded by rollback.');
    }
};
