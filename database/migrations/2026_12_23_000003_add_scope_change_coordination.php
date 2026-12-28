<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // Laravel's SQLite table rebuild cannot preserve expression indexes.
            // ADD COLUMN preserves existing indexes and supports nullable REFERENCES.
            $columns = [
                'finance_scopes' => [
                    'data_revision' => 'INTEGER NOT NULL DEFAULT 0', 'settings_version' => 'INTEGER NOT NULL DEFAULT 0',
                    'active_change_id' => 'INTEGER NULL REFERENCES migration_runs(id) ON DELETE RESTRICT',
                ],
                'migration_runs' => [
                    'scope_id' => 'INTEGER NULL REFERENCES finance_scopes(id) ON DELETE RESTRICT',
                    'from_settings_version' => 'INTEGER NULL', 'input_revision' => 'INTEGER NULL',
                    'options' => 'TEXT NULL', 'result' => 'TEXT NULL', 'preview_expires_at' => 'DATETIME NULL',
                    'published_at' => 'DATETIME NULL', 'lease_epoch' => 'INTEGER NOT NULL DEFAULT 0', 'lease_until' => 'DATETIME NULL',
                ],
            ];
            foreach ($columns as $table => $definitions) {
                foreach ($definitions as $column => $definition) {
                    if (! Schema::hasColumn($table, $column)) {
                        DB::statement("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
                    }
                }
            }
        } else {
            $columns = [
                'finance_scopes' => ['data_revision', 'settings_version', 'active_change_id'],
                'migration_runs' => ['scope_id', 'from_settings_version', 'input_revision', 'options', 'result',
                    'preview_expires_at', 'published_at', 'lease_epoch', 'lease_until'],
            ];
            foreach ($columns as $table => $names) {
                foreach ($names as $name) {
                    if (! Schema::hasColumn($table, $name)) {
                        Schema::table($table, function (Blueprint $blueprint) use ($name): void {
                            match ($name) {
                                'data_revision', 'settings_version', 'lease_epoch' => $blueprint->unsignedBigInteger($name)->default(0),
                                'active_change_id', 'scope_id', 'from_settings_version', 'input_revision' => $blueprint->unsignedBigInteger($name)->nullable(),
                                'options', 'result' => $blueprint->json($name)->nullable(),
                                default => $blueprint->timestamp($name, 6)->nullable(),
                            };
                        });
                    }
                }
            }
        }

        foreach ([['finance_scopes', 'active_change_id', 'migration_runs'], ['migration_runs', 'scope_id', 'finance_scopes']] as [$table, $column, $target]) {
            $exists = collect(Schema::getForeignKeys($table))->contains(fn (array $key): bool => $key['columns'] === [$column]
                && $key['foreign_table'] === $target && $key['foreign_columns'] === ['id']);
            if (! $exists) {
                if (DB::getDriverName() === 'sqlite') {
                    throw new RuntimeException("Missing {$table}.{$column} foreign key; manual schema review is required.");
                }
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->foreign($column)->references('id')->on($target)->restrictOnDelete());
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Scope change coordination cannot be removed without an approved data-preserving migration.');
    }
};
