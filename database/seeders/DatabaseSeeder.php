<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Live seed: roles, permissions and game rooms only — no accounts. Create the first Super Admin
 * with `php artisan pusoy:create-super-admin`.
 *
 * Demo accounts are opt-in for local development only:
 *   php artisan db:seed --class=DevelopmentDataSeeder
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RolesAndPermissionsSeeder::class,
            GameRoomSeeder::class,
        ]);
    }
}
