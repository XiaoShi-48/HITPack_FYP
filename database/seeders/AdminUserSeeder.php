<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class AdminUserSeeder extends Seeder
{

    // updateOrCreate() instead of create() — so re-running this seeder always resets the admin
    // account to match this file (email + password + role), instead of silently doing nothing (or
    // erroring on the duplicate email) if the row already exists with a different password.
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => 'admin@hitpack.com'],
            ['name' => 'Admin', 'password' => Hash::make('admin123'), 'role' => 'admin']
        );
    }
}
