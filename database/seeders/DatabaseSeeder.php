<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Live seed: roles, permissions, game rooms and the starting Super Admins (SuperAdminSeeder).
 * More Super Admins: Super Admin UI or
 * `php artisan pusoy:create-super-admin`.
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
            SuperAdminSeeder::class,
        ]);
    }
}
