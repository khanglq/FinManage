<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['invitation_mail_deliveries', 'email_verification_deliveries'] as $table) {
            if (! Schema::hasColumn($table, 'locale')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->string('locale', 5)->nullable());
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Removing delivery language history requires an explicitly approved migration.');
    }
};
