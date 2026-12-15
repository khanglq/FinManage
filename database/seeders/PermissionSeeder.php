<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Auth\PermissionCatalog;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $catalog = app(PermissionCatalog::class);

        foreach ($catalog->permissionKeys() as $permission) {
            Permission::query()->firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = Role::findOrCreate('admin', 'web');
        $admin->forceFill([
            'slug' => 'admin',
            'display_name' => 'Administrator',
            'description' => 'System administrator',
            'is_system' => true,
        ])->save();
        $admin->syncPermissions($catalog->permissionKeys());

        $user = Role::findOrCreate('user', 'web');
        $user->forceFill([
            'slug' => 'user',
            'display_name' => 'User',
            'description' => 'Standard user',
            'is_system' => true,
        ])->save();
        $user->syncPermissions([
            'dashboard.view',
            'accounts.view',
            'categories.view',
            'transactions.view',
            'transactions.create',
            'transactions.update',
            'transactions.delete',
            'transactions.pay',
            'budgets.view',
            'budgets.create',
            'budgets.update',
            'budgets.delete',
            'goals.view',
            'goals.create',
            'goals.update',
            'goals.delete',
            'goals.deposit',
            'calendar.view',
            'reports.view',
            'reports.transactions.view',
            'reports.monthly.view',
            'reports.income-vs-expense.view',
            'reports.accounts.view',
            'reports.categories.view',
            'reports.export',
            'settings.view',
            'settings.profile.update',
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
