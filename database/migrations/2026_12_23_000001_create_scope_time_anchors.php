<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scope_time_anchors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('scope_id')->constrained('finance_scopes')->restrictOnDelete();
            $table->string('entity_type', 64);
            $table->unsignedBigInteger('entity_id');
            $table->string('field_key', 100);
            $table->dateTime('instant_utc', 6);
            $table->string('source_kind', 32);
            $table->date('original_local_date')->nullable();
            $table->string('origin_zone', 64);
            $table->integer('origin_offset_seconds');
            $table->string('zone_rules_version', 64);
            $table->unsignedBigInteger('source_revision')->default(1);
            $table->timestamps();
            $table->unique(['entity_type', 'entity_id', 'field_key'], 'scope_anchor_entity_field_unique');
            $table->index(['scope_id', 'field_key', 'instant_utc'], 'scope_anchor_projection_index');
        });
        Schema::create('scope_time_anchor_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('scope_id')->constrained('finance_scopes')->restrictOnDelete();
            $table->string('entity_type', 64);
            $table->unsignedBigInteger('entity_id');
            $table->string('field_key', 100);
            $table->json('before_state');
            $table->string('change_kind', 32);
            $table->timestamp('created_at');
            $table->index(['entity_type', 'entity_id', 'field_key'], 'scope_anchor_history_entity_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scope_time_anchor_history');
        Schema::dropIfExists('scope_time_anchors');
    }
};
