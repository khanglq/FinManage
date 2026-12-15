<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_scope_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_scope_id')->constrained('finance_scopes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status')->default('active')->index();
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['finance_scope_id', 'user_id', 'status'],
                'finance_scope_members_scope_user_status_unique',
            );
            $table->index(
                ['finance_scope_id', 'status'],
                'finance_scope_members_scope_status_index',
            );
        });

        Schema::create('finance_scope_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_scope_id')->constrained('finance_scopes')->cascadeOnDelete();
            $table->string('email')->index();
            $table->foreignId('role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->string('role_key')->nullable();
            $table->foreignId('invited_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('pending')->index();
            $table->string('token_hash');
            $table->timestamp('expires_at')->index();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(
                ['finance_scope_id', 'email', 'status'],
                'finance_scope_invitations_scope_email_status_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_scope_invitations');
        Schema::dropIfExists('finance_scope_members');
    }
};
