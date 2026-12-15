<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $expectedColumns = ['id', 'finance_scope_id', 'entity_type', 'entity_id', 'action',
            'actor_user_id', 'reason', 'before_state', 'after_state', 'created_at'];
        if (DB::getDriverName() === 'sqlite' && Schema::hasTable('w01_cohort_state')) {
            $manifest = json_decode((string) DB::table('w01_cohort_state')->where('id', 1)->value('manifest'), true);
            $columns = Schema::hasTable('finance_reporting_revisions')
                ? Schema::getColumnListing('finance_reporting_revisions') : [];
            $triggers = DB::table('sqlite_master')->where('type', 'trigger')
                ->where('tbl_name', 'finance_reporting_revisions')->pluck('name')->all();
            $expectedTriggers = array_map(fn (string $op): string => 'w01_cohort_finance_reporting_revisions_'.$op,
                ['insert', 'update', 'delete']);
            if ($columns !== $expectedColumns || ! is_array($manifest)
                || ($manifest['finance_reporting_revisions'] ?? null) !== $columns
                || array_diff($expectedTriggers, $triggers) !== []) {
                throw new RuntimeException('Prepare a new cohort with reporting revisions before installing the immutable journal.');
            }
            if (! Schema::hasIndex('finance_reporting_revisions', 'report_revision_entity_index')) {
                Schema::table('finance_reporting_revisions', fn (Blueprint $table) => $table->index(
                    ['finance_scope_id', 'entity_type', 'entity_id', 'id'], 'report_revision_entity_index',
                ));
            }
            return;
        }
        if (Schema::hasTable('finance_reporting_revisions')) {
            if (Schema::getColumnListing('finance_reporting_revisions') !== $expectedColumns) {
                throw new RuntimeException('The existing reporting revision table has an unexpected schema.');
            }
            if (! Schema::hasIndex('finance_reporting_revisions', 'report_revision_entity_index')) {
                Schema::table('finance_reporting_revisions', fn (Blueprint $table) => $table->index(
                    ['finance_scope_id', 'entity_type', 'entity_id', 'id'], 'report_revision_entity_index',
                ));
            }
            return;
        }
        Schema::create('finance_reporting_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('finance_scope_id');
            $table->string('entity_type', 32);
            $table->unsignedBigInteger('entity_id');
            $table->string('action', 16);
            $table->unsignedBigInteger('actor_user_id');
            $table->text('reason')->nullable();
            $table->longText('before_state')->nullable();
            $table->longText('after_state')->nullable();
            $table->timestamp('created_at');
            $table->index(['finance_scope_id', 'entity_type', 'entity_id', 'id'], 'report_revision_entity_index');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Removing reporting history requires an explicit data review.');
    }
};
