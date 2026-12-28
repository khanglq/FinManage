<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $global = DB::table('settings')->whereNull('user_id');
        $duplicates = (clone $global)->select('key')->groupBy('key')->havingRaw('COUNT(*) > 1')->pluck('key');
        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('Reconcile duplicate global settings before migration: '.$duplicates->implode(', '));
        }

        $mysql = DB::getDriverName() === 'mysql';
        if (! $mysql && DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Unsupported database for global settings uniqueness.');
        }
        if (! Schema::hasColumn('settings', 'version')) {
            Schema::table('settings', function (Blueprint $table): void {
                $table->unsignedBigInteger('version')->default(1);
            });
        }
        if ($mysql && ! Schema::hasColumn('settings', 'global_key')) {
            Schema::table('settings', function (Blueprint $table): void {
                $table->string('global_key')->nullable()->virtualAs('IF(user_id IS NULL, `key`, NULL)');
            });
        }
        if (! Schema::hasIndex('settings', 'settings_global_key_unique')) {
            if ($mysql) {
                Schema::table('settings', fn (Blueprint $table) => $table->unique('global_key', 'settings_global_key_unique'));
            } else {
                DB::statement('CREATE UNIQUE INDEX settings_global_key_unique ON settings ("key") WHERE user_id IS NULL');
            }
        }

        if (! (clone $global)->where('key', 'currency_catalog')->exists()) {
            DB::table('settings')->insert([
                'user_id' => null, 'key' => 'currency_catalog',
                'value' => json_encode([
                    ['code' => 'VND', 'scale' => 0, 'enabled' => true],
                    ['code' => 'USD', 'scale' => 2, 'enabled' => true],
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            Schema::table('settings', fn (Blueprint $table) => $table->dropUnique('settings_global_key_unique'));
            Schema::table('settings', fn (Blueprint $table) => $table->dropColumn('global_key'));
        } else {
            DB::statement('DROP INDEX settings_global_key_unique');
        }
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn('version'));
        // Preserve the JSON value so a later upgrade retains the administrator's choices.
    }
};
