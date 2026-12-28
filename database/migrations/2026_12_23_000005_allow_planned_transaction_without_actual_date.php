<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->date('transaction_date')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('transactions')->whereNull('transaction_date')->exists()) {
            throw new RuntimeException('Cannot make transaction_date required while planned transactions lack an actual date.');
        }

        Schema::table('transactions', function (Blueprint $table): void {
            $table->date('transaction_date')->nullable(false)->change();
        });
    }
};
