<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::updateOrCreate(
            ['email' => 'admin@example.test'],
            ['name' => 'Admin Demo', 'status' => 'active', 'password' => 'Admin@2027'],
        );

        $user = User::updateOrCreate(
            ['email' => 'user@example.test'],
            ['name' => 'User Demo', 'status' => 'active', 'password' => 'User@2027'],
        );

        foreach ([$admin, $user] as $demoUser) {
            if ($demoUser->wasRecentlyCreated) {
                $demoUser->forceFill(['email_verified_at' => now()])->save();
            }
        }

        $admin->assignRole(Role::where('name', 'admin')->firstOrFail());
        $user->assignRole(Role::where('name', 'user')->firstOrFail());
    }
}
