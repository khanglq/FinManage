<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite rebuilds this table. Do not attempt it once allocation history references payments.
        if (DB::getDriverName() === 'sqlite' && Schema::hasTable('team_settlement_currency_allocations')
            && DB::table('team_settlement_currency_allocations')->exists()) {
            throw new RuntimeException('Payment allocations already exist; a verified migration plan is required.');
        }
        Schema::table('team_settlement_payments', function (Blueprint $table): void {
            // Only the later two-ledger writer may omit a leg, after proving its allocation is zero.
            $table->unsignedBigInteger('team_payment_transaction_id')->nullable()->change();
            $table->unsignedBigInteger('personal_transaction_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring required payment legs needs a verified restore and reconciliation.');
    }
};
