<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicatePersonal = DB::table('finance_scopes')->where('type', 'personal')->whereNotNull('owner_user_id')
            ->select('owner_user_id')->groupBy('owner_user_id')->havingRaw('COUNT(*) > 1')->exists();
        $duplicateEmail = DB::table('users')->selectRaw('LOWER(TRIM(email)) AS normalized_email')
            ->groupByRaw('LOWER(TRIM(email))')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicatePersonal || $duplicateEmail) {
            throw new RuntimeException('Duplicate Personal scopes or normalized emails require an approved resolution before migration.');
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS finance_scopes_personal_owner_unique ON finance_scopes (owner_user_id) WHERE type = 'personal' AND owner_user_id IS NOT NULL");
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS users_normalized_email_unique ON users (LOWER(TRIM(email)))');

            return;
        }
        if (DB::getDriverName() === 'mysql') {
            if (! Schema::hasColumn('finance_scopes', 'personal_owner_key')) {
                Schema::table('finance_scopes', function (Blueprint $table): void {
                    $table->unsignedBigInteger('personal_owner_key')->nullable()->virtualAs("CASE WHEN type = 'personal' THEN owner_user_id ELSE NULL END");
                });
            }
            if (! Schema::hasIndex('finance_scopes', 'finance_scopes_personal_owner_unique')) {
                Schema::table('finance_scopes', fn (Blueprint $table) => $table->unique('personal_owner_key', 'finance_scopes_personal_owner_unique'));
            }
            if (! Schema::hasColumn('users', 'normalized_email_key')) {
                Schema::table('users', function (Blueprint $table): void {
                    $table->string('normalized_email_key')->nullable()->virtualAs('LOWER(TRIM(email))');
                });
            }
            if (! Schema::hasIndex('users', 'users_normalized_email_unique')) {
                Schema::table('users', fn (Blueprint $table) => $table->unique('normalized_email_key', 'users_normalized_email_unique'));
            }

            return;
        }

        throw new RuntimeException('Personal and email uniqueness supports SQLite and MySQL only.');
    }

    public function down(): void
    {
        throw new RuntimeException('Dropping identity uniqueness guards requires an explicitly approved migration.');
    }
};
