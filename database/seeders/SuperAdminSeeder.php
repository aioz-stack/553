<?php

namespace Database\Seeders;

use App\Console\Commands\CreateSuperAdmin;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * The platform's starting Super Admin accounts (part of DatabaseSeeder, production included).
 *
 * Each account is created only if its username is free; an existing account is never changed,
 * so re-seeding never resets a password that was already changed. Change these initial
 * passwords from Change Password right after the first sign-in.
 */
class SuperAdminSeeder extends Seeder
{
    /** @var list<array{username: string, name: string, email: string}> */
    public const ACCOUNTS = [
        ['username' => 'admin', 'name' => 'Super Admin', 'email' => 'admin@pusoy553.test'],
        ['username' => 'csrloader3', 'name' => 'CSR Loader 3', 'email' => 'csrloader3@pusoy553.test'],
    ];

    public const INITIAL_PASSWORD = 'password';

    public function run(): void
    {
        foreach (self::ACCOUNTS as $account) {
            if (User::query()->where('username', $account['username'])->orWhere('email', $account['email'])->exists()) {
                $this->command?->warn("Skipped {$account['username']}: username or email already in use.");

                continue;
            }

            CreateSuperAdmin::bootstrap($account['name'], $account['username'], $account['email'], self::INITIAL_PASSWORD);
            $this->command?->info("Super Admin [{$account['username']}] created.");
        }
    }
}
