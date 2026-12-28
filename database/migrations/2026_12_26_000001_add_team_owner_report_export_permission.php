<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'name' => 'reports.export', 'guard_name' => 'web',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $permissionId = DB::table('permissions')->where('name', 'reports.export')->where('guard_name', 'web')->value('id');
        $owners = DB::table('roles')->join('finance_scopes', 'finance_scopes.id', '=', 'roles.finance_scope_id')
            ->where('finance_scopes.type', 'team')->where('roles.name', 'team-owner')
            ->where('roles.guard_name', 'web')->pluck('roles.id');
        foreach ($owners as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new LogicException('Team report export grants require an explicit rollback plan.');
    }
};
