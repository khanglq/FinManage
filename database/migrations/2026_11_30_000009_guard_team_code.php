<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicate = DB::table('finance_scopes')->where('type', 'team')->whereNotNull('code')
            ->selectRaw('LOWER(TRIM(code)) AS normalized_code, COUNT(*) AS total')
            ->groupByRaw('LOWER(TRIM(code))')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicate) {
            throw new RuntimeException('Duplicate team codes must be resolved before migration.');
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS finance_scopes_team_code_unique ON finance_scopes (LOWER(TRIM(code))) WHERE type='team' AND code IS NOT NULL");

            return;
        }
        if (DB::getDriverName() === 'mysql') {
            if (! Schema::hasColumn('finance_scopes', 'team_code_key')) {
                Schema::table('finance_scopes', fn (Blueprint $table) => $table->string('team_code_key', 100)->nullable()->virtualAs("CASE WHEN type = 'team' THEN LOWER(TRIM(code)) ELSE NULL END"));
            }
            if (! Schema::hasIndex('finance_scopes', 'finance_scopes_team_code_unique')) {
                Schema::table('finance_scopes', fn (Blueprint $table) => $table->unique('team_code_key', 'finance_scopes_team_code_unique'));
            }

            return;
        }

        throw new RuntimeException('Team code uniqueness supports SQLite and MySQL only.');
    }

    public function down(): void
    {
        throw new RuntimeException('Removing the team code guard requires an explicitly approved migration.');
    }
};
