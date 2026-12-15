<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_transaction_split_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transaction_id')->constrained('transactions');
            $table->foreignId('finance_scope_id')->constrained('finance_scopes');
            $table->foreignId('actor_user_id')->constrained('users');
            $table->unsignedInteger('version');
            $table->string('action', 20);
            $table->json('before_state');
            $table->json('after_state');
            $table->timestamp('created_at');
            $table->unique(['transaction_id', 'version'], 'team_split_revision_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_transaction_split_revisions');
    }
};
