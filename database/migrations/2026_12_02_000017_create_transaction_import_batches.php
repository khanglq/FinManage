<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const COLUMNS = [
        'id', 'finance_scope_id', 'project_id', 'actor_user_id', 'file_digest', 'storage_path',
        'original_name', 'status', 'row_count', 'errors', 'validation_snapshot', 'transaction_ids', 'row_limit',
        'byte_limit', 'expires_at', 'committed_at', 'created_at', 'updated_at',
    ];

    public function up(): void
    {
        $exists = Schema::hasTable('transaction_import_batches');
        if (DB::getDriverName() === 'sqlite' && Schema::hasTable('w01_cohort_state')) {
            $manifest = json_decode((string) DB::table('w01_cohort_state')->where('id', 1)->value('manifest'), true);
            $columns = $exists ? Schema::getColumnListing('transaction_import_batches') : [];
            $triggers = DB::table('sqlite_master')->where('type', 'trigger')
                ->where('tbl_name', 'transaction_import_batches')->pluck('name')->all();
            $required = array_map(fn (string $operation): string => 'w01_cohort_transaction_import_batches_'.$operation,
                ['insert', 'update', 'delete']);
            if ($columns !== self::COLUMNS || ! is_array($manifest)
                || ($manifest['transaction_import_batches'] ?? null) !== $columns
                || array_diff($required, $triggers) !== []) {
                throw new RuntimeException('Prepare a new cohort with import batches before installing the immutable journal.');
            }
            return;
        }

        if ($exists) {
            if (Schema::getColumnListing('transaction_import_batches') !== self::COLUMNS) {
                throw new RuntimeException('The existing transaction import batch table has an unexpected schema.');
            }
            return;
        }

        Schema::create('transaction_import_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('finance_scope_id')->constrained('finance_scopes')->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained('projects')->restrictOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->char('file_digest', 64);
            $table->string('storage_path');
            $table->string('original_name');
            $table->string('status', 20);
            $table->unsignedInteger('row_count');
            $table->longText('errors');
            $table->longText('validation_snapshot');
            $table->longText('transaction_ids');
            $table->unsignedInteger('row_limit');
            $table->unsignedBigInteger('byte_limit');
            $table->timestamp('expires_at');
            $table->timestamp('committed_at')->nullable();
            $table->timestamps();
            $table->index(['finance_scope_id', 'actor_user_id', 'created_at'], 'import_batches_actor_scope_index');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Removing import batch history requires an explicit data review.');
    }
};
