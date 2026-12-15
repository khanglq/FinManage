<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_category_mappings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_sub_category_id')->constrained('sub_categories')->restrictOnDelete();
            $table->foreignId('target_scope_id')->constrained('finance_scopes')->restrictOnDelete();
            $table->foreignId('target_sub_category_id')->constrained('sub_categories')->restrictOnDelete();
            $table->string('mapping_type')->default('default');
            $table->decimal('allocation_percent', 5, 2)->default(100);
            $table->integer('priority')->default(0);
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(
                ['source_sub_category_id', 'target_scope_id', 'mapping_type'],
                'finance_category_mappings_source_target_type_index',
            );
            $table->index(
                ['target_scope_id', 'target_sub_category_id'],
                'finance_category_mappings_target_category_index',
            );
            $table->index(
                ['effective_from', 'effective_to'],
                'finance_category_mappings_effective_dates_index',
            );
        });

        Schema::create('transaction_category_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->foreignId('target_scope_id')->constrained('finance_scopes')->restrictOnDelete();
            $table->foreignId('target_sub_category_id')->constrained('sub_categories')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['transaction_id', 'target_scope_id'],
                'transaction_category_overrides_transaction_target_unique',
            );
            $table->index(
                ['target_scope_id', 'target_sub_category_id'],
                'transaction_category_overrides_target_category_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_category_overrides');
        Schema::dropIfExists('finance_category_mappings');
    }
};
