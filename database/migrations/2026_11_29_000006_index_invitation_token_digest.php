<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('finance_scope_invitations', 'token_digest')) {
            Schema::table('finance_scope_invitations', fn (Blueprint $table) => $table->string('token_digest', 64)->nullable());
        }
        if (! Schema::hasIndex('finance_scope_invitations', 'invitations_token_digest_unique')) {
            Schema::table('finance_scope_invitations', fn (Blueprint $table) => $table->unique('token_digest', 'invitations_token_digest_unique'));
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Removing the invitation lookup guard requires an explicitly approved migration.');
    }
};
