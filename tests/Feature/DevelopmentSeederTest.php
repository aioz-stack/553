<?php

use App\Console\Commands\CreateSuperAdmin;
use App\Enums\Currency;
use App\Enums\Role;
use App\Enums\WalletType;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Users\UserManagementService;
use App\Services\Wallet\WalletService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function seededBalances(): array
{
    $u = fn (string $name) => User::query()->where('username', $name)->firstOrFail();

    return [
        'super' => balance($u('superadmin'), Currency::CH, WalletType::Allocation),
        'admin' => balance($u('demoadmin'), Currency::CH, WalletType::Allocation),
        'agent' => balance($u('agent'), Currency::CH, WalletType::Allocation),
        'agent2' => balance($u('agent2'), Currency::CH, WalletType::Allocation),
        'player' => balance($u('player'), Currency::CH),
        'demo12' => balance($u('demo12'), Currency::CH),
    ];
}

test('db:seed works on a fresh database: the Super Admin issues a Chips float and loads it down the hierarchy', function () {
    $this->seed([DatabaseSeeder::class, DevelopmentDataSeeder::class]);

    expect(seededBalances())->toBe([
        'super' => 480_000_00, // 1,000,000 issued − 500,000 admin − 2 × 10,000 agents
        'admin' => 500_000_00,
        'agent' => 3_000_00,   // 10,000 − 7 × 1,000 welcome Chips
        'agent2' => 4_000_00,  // 10,000 − 6 × 1,000
        'player' => 1_000_00,
        'demo12' => 1_000_00,
    ])->and(app(WalletService::class)->reconcile()['ok'])->toBeTrue();
});

test('db:seed can run again: nothing is created or moved twice', function () {
    $this->seed([DatabaseSeeder::class, DevelopmentDataSeeder::class]);
    $users = User::query()->count();
    $transactions = WalletTransaction::query()->count();
    $balances = seededBalances();

    $this->seed([DatabaseSeeder::class, DevelopmentDataSeeder::class]);

    expect(User::query()->count())->toBe($users)
        ->and(WalletTransaction::query()->count())->toBe($transactions)
        ->and(seededBalances())->toBe($balances);
});

test('db:seed finishes a half-seeded database (accounts created, no Chips or players yet)', function () {
    // What an interrupted run leaves behind: the first accounts exist, nothing else.
    $super = CreateSuperAdmin::bootstrap('Super Admin', 'superadmin', 'superadmin@pusoy.test', 'password');
    $users = app(UserManagementService::class);
    foreach ([['demoadmin', Role::Administrator], ['agent', Role::Agent], ['agent2', Role::Agent]] as [$name, $role]) {
        $users->create($super, $role, ['name' => $name, 'username' => $name, 'email' => "{$name}@pusoy.test", 'password' => 'password']);
    }

    $this->seed([DatabaseSeeder::class, DevelopmentDataSeeder::class]);

    expect(seededBalances()['player'])->toBe(1_000_00)
        ->and(User::query()->where('username', 'superadmin')->count())->toBe(1)
        ->and(User::query()->where('username', 'like', 'demo%')->where('role', Role::Player->value)->count())->toBe(12)
        ->and(app(WalletService::class)->reconcile()['ok'])->toBeTrue();
});

test('the live db:seed creates only the starting Super Admins; demo accounts are opt-in', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class); // re-run: nothing doubles

    $users = User::query()->orderBy('username')->get();

    expect($users->pluck('username')->all())->toBe(['admin', 'csrloader3'])
        ->and($users->every(fn (User $u) => $u->isSuperAdmin() && $u->isActive() && $u->access_level === '1 - Super Admin'))->toBeTrue()
        ->and(Hash::check('password', $users[0]->password))->toBeTrue();
});

test('re-seeding never overwrites an existing account with the same username', function () {
    $existing = CreateSuperAdmin::bootstrap('Owner', 'admin', 'owner@example.com', 'a-changed-password');

    $this->seed(DatabaseSeeder::class);

    expect(Hash::check('a-changed-password', $existing->fresh()->password))->toBeTrue()
        ->and(User::query()->where('username', 'admin')->count())->toBe(1);
});

test('users.access_level shows each account\'s rank in the hierarchy', function () {
    $this->seed([DatabaseSeeder::class, DevelopmentDataSeeder::class]);
    $level = fn (string $username) => User::query()->where('username', $username)->value('access_level');

    expect($level('superadmin'))->toBe('1 - Super Admin')
        ->and($level('demoadmin'))->toBe('2 - Administrator')
        ->and($level('agent'))->toBe('4 - Incorporator')
        ->and($level('demo1'))->toBe('6 - Player');
});
