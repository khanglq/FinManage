<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_split_currency_bases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('split_id')->constrained('team_transaction_splits')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('previous_basis_id')->nullable()
                ->constrained('team_split_currency_bases', indexName: 'team_split_basis_previous_fk')->restrictOnDelete();
            $table->foreignId('team_scope_id')->constrained('finance_scopes')->restrictOnDelete();
            $table->foreignId('personal_scope_id')->constrained('finance_scopes')->restrictOnDelete();
            $table->char('source_currency', 3);
            $table->text('source_amount');
            $table->char('team_currency', 3);
            $table->decimal('team_amount', 18, 3);
            $table->char('personal_currency', 3);
            $table->decimal('personal_amount', 18, 3);
            $table->foreignId('migration_run_id')->constrained('migration_runs')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->json('source_evidence');
            $table->timestamps();
            $table->unique(['split_id', 'version'], 'team_split_currency_basis_version_unique');
            $table->unique('previous_basis_id', 'team_split_currency_basis_previous_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Currency obligation history requires a verified restore; it cannot be discarded by rollback.');
    }
};
