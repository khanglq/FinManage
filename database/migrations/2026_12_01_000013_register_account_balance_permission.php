<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function (): void {
            $permission = Permission::findOrCreate('accounts.balance.view', 'web');
            $admin = Role::query()->where('name', 'admin')->where('guard_name', 'web')
                ->whereNull('finance_scope_id')->whereNull('project_id')->where('is_system', true)->first();
            $admin?->givePermissionTo($permission);
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new RuntimeException('Reverting balance grants requires an explicit access review.');
    }
};
