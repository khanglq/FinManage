<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scope_creation_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('scope_type', 32);
            $table->uuid('request_key');
            $table->char('payload_hash', 64);
            $table->foreignId('finance_scope_id')->nullable()->constrained('finance_scopes')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'scope_type', 'request_key'], 'scope_creation_request_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scope_creation_requests');
    }
};
