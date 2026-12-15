<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_scope_access_audits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('finance_scope_id');
            $table->unsignedBigInteger('actor_user_id');
            $table->unsignedBigInteger('target_user_id')->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('invitation_id')->nullable();
            $table->string('action', 64);
            $table->json('details')->nullable();
            $table->timestamp('created_at');
            $table->index(['finance_scope_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_scope_access_audits');
    }
};
