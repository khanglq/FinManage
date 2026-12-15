<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicate = DB::table('finance_scopes')->where('type', 'organization')->whereNotNull('code')
            ->selectRaw('LOWER(TRIM(code)) AS normalized_code, COUNT(*) AS total')
            ->groupByRaw('LOWER(TRIM(code))')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicate) throw new RuntimeException('Duplicate organization codes must be resolved before migration.');
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS finance_scopes_org_code_unique ON finance_scopes (LOWER(TRIM(code))) WHERE type='organization' AND code IS NOT NULL");
            return;
        }
        if (DB::getDriverName() === 'mysql') {
            if (! Schema::hasColumn('finance_scopes', 'organization_code_key')) {
                Schema::table('finance_scopes', fn (Blueprint $table) => $table->string('organization_code_key', 100)->nullable()->virtualAs("CASE WHEN type = 'organization' THEN LOWER(TRIM(code)) ELSE NULL END"));
            }
            if (! Schema::hasIndex('finance_scopes', 'finance_scopes_org_code_unique')) {
                Schema::table('finance_scopes', fn (Blueprint $table) => $table->unique('organization_code_key', 'finance_scopes_org_code_unique'));
            }
            return;
        }
        throw new RuntimeException('Organization code uniqueness supports SQLite and MySQL only.');
    }

    public function down(): void
    {
        throw new RuntimeException('Removing the organization code guard requires an explicitly approved migration.');
    }
};
