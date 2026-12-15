<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['sqlite', 'mysql'], true)) {
            throw new RuntimeException('Workspace code migration supports SQLite and MySQL only.');
        }
        if (! Schema::hasTable('workspace_code_migration_log')) {
            Schema::create('workspace_code_migration_log', function (Blueprint $table): void {
                $table->id();
                $table->string('workspace_type', 20);
                $table->unsignedBigInteger('workspace_id');
                $table->string('old_code')->nullable();
                $table->string('new_code');
                $table->timestamp('created_at');
                $table->unique(['workspace_type', 'workspace_id'], 'workspace_code_conversion_unique');
            });
        }

        DB::transaction(function (): void {
            foreach (['project', 'organization', 'team'] as $kind) {
                $table = $kind === 'project' ? 'projects' : 'finance_scopes';
                $query = DB::table($table)->orderBy('id');
                if ($kind !== 'project') $query->where('type', $kind);
                $seen = [];
                foreach ($query->get() as $row) {
                    $code = (string) ($row->code ?? '');
                    $pattern = $kind === 'team' ? '/^[A-Za-z0-9_-]{1,100}$/D' : '/^[A-Za-z0-9_-]{1,64}$/D';
                    $normalized = strtolower(trim($code));
                    $invalid = ! preg_match($pattern, $code) || ctype_digit($code) || $normalized === 'create' || isset($seen[$normalized]);
                    if (! $invalid) {
                        $seen[$normalized] = true;
                        continue;
                    }
                    $base = $kind.'-legacy-'.substr(hash('sha256', $kind.':'.$row->id), 0, 12);
                    $candidate = $base;
                    for ($suffix = 1; ; $suffix++) {
                        $existing = DB::table($table)->whereRaw('LOWER(TRIM(code)) = ?', [strtolower($candidate)])->where('id', '!=', $row->id);
                        if ($kind !== 'project') $existing->where('type', $kind);
                        if (! isset($seen[strtolower($candidate)]) && ! $existing->exists()) break;
                        $candidate = $base.'-'.$suffix;
                    }
                    DB::table($table)->where('id', $row->id)->update(['code' => $candidate]);
                    if ($kind === 'project' && $row->finance_scope_id !== null) {
                        DB::table('finance_scopes')->where('id', $row->finance_scope_id)->where('type', 'project')->update(['code' => $candidate]);
                    }
                    DB::table('workspace_code_migration_log')->insert([
                        'workspace_type' => $kind, 'workspace_id' => $row->id,
                        'old_code' => $row->code, 'new_code' => $candidate, 'created_at' => now(),
                    ]);
                    $seen[strtolower($candidate)] = true;
                }
            }
        });

        $duplicates = DB::table('projects')->whereNotNull('code')
            ->selectRaw('LOWER(TRIM(code)) AS normalized_code, COUNT(*) AS total')
            ->groupByRaw('LOWER(TRIM(code))')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicates) throw new RuntimeException('Duplicate project codes must be resolved before migration.');
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS projects_normalized_code_unique ON projects (LOWER(TRIM(code)))');
            return;
        }
        if (! Schema::hasColumn('projects', 'normalized_code_key')) {
            Schema::table('projects', fn (Blueprint $table) => $table->string('normalized_code_key', 64)->nullable()->virtualAs('LOWER(TRIM(code))'));
        }
        if (! Schema::hasIndex('projects', 'projects_normalized_code_unique')) {
            Schema::table('projects', fn (Blueprint $table) => $table->unique('normalized_code_key', 'projects_normalized_code_unique'));
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Removing workspace code guards or restoring old codes requires an explicitly approved migration.');
    }
};
