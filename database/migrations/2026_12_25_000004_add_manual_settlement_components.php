<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('team_settlement_manual_rates', 'component_allocations')) {
            Schema::table('team_settlement_manual_rates', function (Blueprint $table): void {
                $table->json('component_allocations')->nullable();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Manual payment evidence requires a verified backup.');
    }
};
