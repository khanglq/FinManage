<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_intent_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('initiated_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('operation_type', 64);
            $table->string('public_key', 100);
            $table->char('intent_digest', 64);
            $table->foreignId('finance_operation_id')->nullable()->constrained('finance_operations')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['initiated_by_user_id', 'operation_type', 'public_key'], 'finance_intent_claim_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_intent_claims');
    }
};
