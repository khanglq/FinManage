<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('team_settlement_manual_rates')) return;
        Schema::create('team_settlement_manual_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_id')->unique()->constrained('team_settlement_payments')->restrictOnDelete();
            $table->foreignId('basis_id')->constrained('team_settlement_currency_bases')->restrictOnDelete();
            $table->char('team_currency', 3);
            $table->decimal('team_amount', 18, 3);
            $table->char('personal_currency', 3);
            $table->decimal('personal_amount', 18, 3);
            $table->string('rate', 40);
            $table->foreignId('entered_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Manual payment evidence requires a verified backup.');
    }
};
