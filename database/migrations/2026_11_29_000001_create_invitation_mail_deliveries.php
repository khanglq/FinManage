<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitation_mail_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invitation_id')->constrained('finance_scope_invitations');
            $table->string('token_hash_snapshot');
            $table->text('encrypted_token');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts');
            $table->string('lease_token', 36)->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamps();
            $table->index(['status', 'locked_until']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Dropping invitation delivery history requires an explicitly approved migration.');
    }
};
