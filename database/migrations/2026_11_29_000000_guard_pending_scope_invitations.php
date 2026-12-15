<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('finance_scope_invitations')
            ->where('status', 'pending')
            ->selectRaw('finance_scope_id, LOWER(TRIM(email)) AS normalized_email, COUNT(*) AS total')
            ->groupByRaw('finance_scope_id, LOWER(TRIM(email))')
            ->havingRaw('COUNT(*) > 1')->first();
        if ($duplicates) {
            throw new RuntimeException('Duplicate pending invitations require an approved resolution before migration.');
        }

        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS invitations_pending_scope_email_unique ON finance_scope_invitations (finance_scope_id, LOWER(TRIM(email))) WHERE status = 'pending'");

            return;
        }
        if ($driver === 'mysql') {
            if (! Schema::hasColumn('finance_scope_invitations', 'pending_email_key')) {
                Schema::table('finance_scope_invitations', function (Blueprint $table): void {
                    $table->string('pending_email_key')->nullable()->storedAs("CASE WHEN status = 'pending' THEN LOWER(TRIM(email)) ELSE NULL END");
                });
            }
            if (! Schema::hasIndex('finance_scope_invitations', 'invitations_pending_scope_email_unique')) {
                Schema::table('finance_scope_invitations', function (Blueprint $table): void {
                    $table->unique(['finance_scope_id', 'pending_email_key'], 'invitations_pending_scope_email_unique');
                });
            }

            return;
        }

        throw new RuntimeException('Pending invitation uniqueness is supported only on SQLite and MySQL.');
    }

    public function down(): void
    {
        throw new RuntimeException('Dropping the pending invitation guard requires an explicitly approved migration.');
    }
};
