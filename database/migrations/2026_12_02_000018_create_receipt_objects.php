<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = [
        'id', 'finance_scope_id', 'transaction_id', 'storage_path', 'file_digest', 'file_size',
        'mime', 'original_name', 'expires_at', 'linked_at', 'created_at', 'updated_at',
    ];

    public function up(): void
    {
        $exists = Schema::hasTable('receipt_objects');
        if (DB::getDriverName() === 'sqlite' && Schema::hasTable('w01_cohort_state')) {
            $manifest = json_decode((string) DB::table('w01_cohort_state')->where('id', 1)->value('manifest'), true);
            $columns = $exists ? Schema::getColumnListing('receipt_objects') : [];
            $triggers = DB::table('sqlite_master')->where('type', 'trigger')->where('tbl_name', 'receipt_objects')->pluck('name')->all();
            $required = array_map(fn (string $operation): string => 'w01_cohort_receipt_objects_'.$operation, ['insert', 'update', 'delete']);
            if ($columns !== self::COLUMNS || ! is_array($manifest) || ($manifest['receipt_objects'] ?? null) !== $columns
                || array_diff($required, $triggers) !== []) {
                throw new RuntimeException('Prepare a new cohort with receipt objects before installing the immutable journal.');
            }

            return;
        }

        if ($exists) {
            if (Schema::getColumnListing('receipt_objects') !== self::COLUMNS) {
                throw new RuntimeException('Unexpected receipt object schema.');
            }

            return;
        }
        Schema::create('receipt_objects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('finance_scope_id')->constrained('finance_scopes')->restrictOnDelete();
            $table->foreignId('transaction_id')->constrained('transactions')->restrictOnDelete();
            $table->string('storage_path')->unique();
            $table->char('file_digest', 64);
            $table->unsignedBigInteger('file_size');
            $table->string('mime');
            $table->string('original_name');
            $table->timestamp('expires_at');
            $table->timestamp('linked_at');
            $table->timestamps();
            $table->index(['finance_scope_id', 'transaction_id'], 'receipt_objects_scope_transaction_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Removing receipt object history requires an explicit data review.');
    }
};
