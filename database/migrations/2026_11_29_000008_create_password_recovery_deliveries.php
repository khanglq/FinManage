<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_recovery_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('email');
            $table->string('locale', 5)->nullable();
            $table->string('password_digest', 64);
            $table->string('token_digest', 64)->unique();
            $table->text('encrypted_token');
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts');
            $table->string('lease_token', 36)->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamps();
            $table->index(['status', 'locked_until']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Removing password recovery history requires an explicitly approved migration.');
    }
};
