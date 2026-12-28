<?php

use App\Enums\FinanceScopeType;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $financeTables = [
        'accounts',
        'categories',
        'sub_categories',
        'transactions',
        'budgets',
        'goals',
    ];

    public function up(): void
    {
        $defaultOrganizationId = $this->ensureDefaultOrganization();

        $this->ensureProjectScopes($defaultOrganizationId);
        $this->addFinanceScopeColumns();
        $this->backfillFinanceRows($defaultOrganizationId);
    }

    public function down(): void
    {
        $this->dropFinanceScopeColumns();

        $defaultOrganizationId = DB::table('finance_scopes')
            ->where('type', FinanceScopeType::Organization->value)
            ->where('code', DefaultOrganizationScopeService::CODE)
            ->value('id');

        if ($defaultOrganizationId !== null) {
            DB::table('finance_scopes')
                ->where('parent_scope_id', $defaultOrganizationId)
                ->update(['parent_scope_id' => null]);

            DB::table('finance_scopes')
                ->where('id', $defaultOrganizationId)
                ->delete();
        }
    }

    private function ensureDefaultOrganization(): int
    {
        $existingId = DB::table('finance_scopes')
            ->where('type', FinanceScopeType::Organization->value)
            ->where('code', DefaultOrganizationScopeService::CODE)
            ->value('id');

        if ($existingId !== null) {
            return (int) $existingId;
        }

        $now = now();

        // Record provenance only for an empty installation created by this
        // migration. An existing installation with historical data is never
        // assigned an inferred historical timezone.
        $emptyInstall = ! DB::table('users')->exists() && ! DB::table('projects')->exists();
        foreach ($this->financeTables as $table) {
            $emptyInstall = $emptyInstall && ! DB::table($table)->exists();
        }
        $metadata = ['system_default' => true];
        if ($emptyInstall) {
            $metadata['currency_bootstrap'] = config('finmanage.currency', 'VND');
            $metadata['timezone_bootstrap'] = app(\App\Services\Scopes\BusinessTimezone::class)->forNewScope();
        }

        return (int) DB::table('finance_scopes')->insertGetId([
            'type' => FinanceScopeType::Organization->value,
            'parent_scope_id' => null,
            'owner_user_id' => null,
            'created_by_user_id' => null,
            'name' => DefaultOrganizationScopeService::NAME,
            'code' => DefaultOrganizationScopeService::CODE,
            'status' => 'active',
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function ensureProjectScopes(int $defaultOrganizationId): void
    {
        DB::table('projects')
            ->whereNull('finance_scope_id')
            ->orderBy('id')
            ->each(function (object $project) use ($defaultOrganizationId): void {
                $now = now();
                $scopeId = DB::table('finance_scopes')->insertGetId([
                    'type' => FinanceScopeType::Project->value,
                    'parent_scope_id' => $defaultOrganizationId,
                    'owner_user_id' => $project->created_by_user_id,
                    'created_by_user_id' => $project->created_by_user_id,
                    'name' => $project->name,
                    'code' => $project->code,
                    'status' => $project->status ?: 'active',
                    'metadata' => json_encode(['legacy_project_id' => $project->id]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('projects')
                    ->where('id', $project->id)
                    ->update([
                        'finance_scope_id' => $scopeId,
                        'updated_at' => $now,
                    ]);
            });

        DB::table('finance_scopes')
            ->where('type', FinanceScopeType::Project->value)
            ->whereNull('parent_scope_id')
            ->update(['parent_scope_id' => $defaultOrganizationId]);
    }

    private function addFinanceScopeColumns(): void
    {
        foreach ($this->financeTables as $tableName) {
            if (Schema::hasColumn($tableName, 'finance_scope_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->foreignId('finance_scope_id')
                    ->nullable()
                    ->after('project_id')
                    ->constrained('finance_scopes')
                    ->restrictOnDelete();
            });
        }
    }

    private function backfillFinanceRows(int $defaultOrganizationId): void
    {
        foreach ($this->financeTables as $tableName) {
            DB::table($tableName)
                ->whereNull('finance_scope_id')
                ->whereNull('project_id')
                ->update(['finance_scope_id' => $defaultOrganizationId]);

            DB::table($tableName)
                ->whereNull('finance_scope_id')
                ->whereNotNull('project_id')
                ->orderBy('id')
                ->each(function (object $row) use ($tableName): void {
                    $scopeId = DB::table('projects')
                        ->where('id', $row->project_id)
                        ->value('finance_scope_id');

                    if ($scopeId === null) {
                        return;
                    }

                    DB::table($tableName)
                        ->where('id', $row->id)
                        ->update(['finance_scope_id' => $scopeId]);
                });
        }
    }

    private function dropFinanceScopeColumns(): void
    {
        foreach (array_reverse($this->financeTables) as $tableName) {
            if (! Schema::hasColumn($tableName, 'finance_scope_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('finance_scope_id');
            });
        }
    }
};
