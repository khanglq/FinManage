<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('scope_time_anchor_history', 'source_revision')) {
            Schema::table('scope_time_anchor_history', function (Blueprint $table): void {
                $table->unsignedBigInteger('source_revision')->default(0);
            });
        }
    }

    public function down(): void
    {
        Schema::table('scope_time_anchor_history', function (Blueprint $table): void {
            $table->dropColumn('source_revision');
        });
    }
};
