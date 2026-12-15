<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            if (DB::transactionLevel() !== 0) {
                throw new RuntimeException('Cần chạy thay đổi schema SQLite ngoài transaction đang mở.');
            }
            $foreignKeysEnabled = (bool) DB::selectOne('PRAGMA foreign_keys')->foreign_keys;
            DB::statement('PRAGMA foreign_keys = OFF');
            try {
                DB::transaction(function (): void {
                    $this->dropColumns();
                    if (DB::select('PRAGMA foreign_key_check') !== []) {
                        throw new RuntimeException('Khóa ngoại SQLite không toàn vẹn sau thay đổi schema.');
                    }
                });
            } finally {
                if ($foreignKeysEnabled) {
                    DB::statement('PRAGMA foreign_keys = ON');
                }
            }

            return;
        }

        $this->dropColumns();
    }

    private function dropColumns(): void
    {
        foreach (['transactions', 'budgets'] as $table) {
            $legacy = ['global_sub_category_id', 'project_sub_category_id'];
            $present = array_filter($legacy, fn (string $column) => Schema::hasColumn($table, $column));
            if ($present === []) {
                continue;
            }
            if (count($present) !== 2) {
                throw new RuntimeException("Schema category cũ của {$table} không đầy đủ; cần kiểm tra trước khi tiếp tục.");
            }
            $invalid = DB::table("{$table} as t")
                ->leftJoin('sub_categories as s', 's.id', '=', 't.sub_category_id')
                ->where(fn ($query) => $query->whereNull('s.id')
                    ->orWhereColumn('s.finance_scope_id', '!=', 't.finance_scope_id')
                    ->orWhere(fn ($q) => $q->whereNull('s.finance_scope_id')->whereNotNull('t.finance_scope_id'))
                    ->orWhere(fn ($q) => $q->whereNotNull('s.finance_scope_id')->whereNull('t.finance_scope_id')))
                ->exists();
            if ($invalid) {
                throw new RuntimeException("{$table} có hạng mục khác phạm vi; cần xử lý trước khi bỏ cột cũ.");
            }
        }

        foreach (['transactions', 'budgets'] as $table) {
            if (! Schema::hasColumn($table, 'global_sub_category_id')) {
                continue;
            }
            $sqlite = DB::getDriverName() === 'sqlite';
            $sequence = $sqlite ? DB::table('sqlite_sequence')->where('name', $table)->value('seq') : null;
            if ($sqlite && DB::table('sqlite_master')->where('type', 'trigger')->where('tbl_name', $table)->exists()) {
                throw new RuntimeException("{$table} có trigger cần kiểm tra trước khi sửa schema SQLite.");
            }
            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                $blueprint->dropForeign(['global_sub_category_id']);
                $blueprint->dropForeign(['project_sub_category_id']);
                if ($table === 'transactions') {
                    $blueprint->dropIndex('transactions_global_sub_category_date_index');
                    $blueprint->dropIndex('transactions_project_sub_category_date_index');
                }
                $blueprint->dropColumn(['global_sub_category_id', 'project_sub_category_id']);
            });
            if ($sqlite && $sequence !== null) {
                DB::table('sqlite_sequence')->where('name', $table)->update(['seq' => $sequence]);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Không thể khôi phục giá trị category cũ bằng rollback; sử dụng bản sao lưu đã kiểm tra.');
    }
};
