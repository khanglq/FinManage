<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_verification_deliveries', function (Blueprint $table): void {
            $table->string('purpose', 20)->default('verify');
            $table->string('source_email')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Dropping verification history fields requires an explicitly approved migration.');
    }
};
