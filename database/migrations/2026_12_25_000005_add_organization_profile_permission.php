<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'name' => 'organizations.profile.update', 'guard_name' => 'web',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $permissionId = DB::table('permissions')->where('name', 'organizations.profile.update')->where('guard_name', 'web')->value('id');
        $owners = DB::table('roles')->join('finance_scopes', 'finance_scopes.id', '=', 'roles.finance_scope_id')
            ->where('finance_scopes.type', 'organization')->where('roles.name', 'organization-owner')
            ->where('roles.guard_name', 'web')->pluck('roles.id');
        foreach ($owners as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new LogicException('Profile permission and grants require an explicit rollback plan.');
    }
};
