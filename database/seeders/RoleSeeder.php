<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['name' => 'admin', 'slug' => 'admin', 'display_name' => 'Administrator', 'is_system' => true],
            ['name' => 'user', 'slug' => 'user', 'display_name' => 'User', 'is_system' => true],
        ] as $role) {
            Role::updateOrCreate(
                ['name' => $role['name'], 'guard_name' => 'web'],
                ['slug' => $role['slug'], 'display_name' => $role['display_name'], 'is_system' => $role['is_system']],
            );
        }
    }
}
