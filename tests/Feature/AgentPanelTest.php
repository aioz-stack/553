<?php

use App\Enums\CommissionStatus;
use App\Enums\Currency;
use App\Enums\WalletType;
use App\Events\PanelUpdated;
use App\Models\AgentCommission;
use App\Models\ChipLoad;
use App\Models\User;
use App\Services\Agent\PayoutService;
use App\Services\Users\ReferralService;
use App\Services\Wallet\WalletService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

function agpJoin(User $admin, string $code, string $type, string $username): User
{
    $user = app(ReferralService::class)->register(['name' => $username, 'username' => $username, 'email' => "{$username}@t.test", 'password' => 'secret123'], $code, $type);

    return app(ReferralService::class)->approve($admin, $user);
}

/** Incorporator → two Master Agents, one player each, plus an unrelated Incorporator with its own player. */
function agpTree(): array
{
    $super = superAdmin();
    $agent = agpJoin($super, app(ReferralService::class)->codeFor($super), 'agent', 'tagent');
    $master = agpJoin($super, $agent->referral_code, 'agent', 'tmaster');
    $master2 = agpJoin($super, $agent->referral_code, 'agent', 'tmaster2');
    $pAgent = agpJoin($super, $agent->referral_code, 'player', 'pagent');
    $pMaster = agpJoin($super, $master->referral_code, 'player', 'pmaster');
    $pMaster2 = agpJoin($super, $master2->referral_code, 'player', 'pmaster2');
    $other = agpJoin($super, app(ReferralService::class)->codeFor($super), 'agent', 'tother');
    $pOther = agpJoin($super, $other->referral_code, 'player', 'pother');

    foreach ([$agent, $master, $master2, $other] as $u) {
        fund($u, 100_000);
    }

    return compact('super', 'agent', 'master', 'master2', 'pAgent', 'pMaster', 'pMaster2', 'other', 'pOther');
}

test('the Master Agent panel shows its own downline only, with the same screens as the Admin Panel', function () {
    $t = agpTree();
    $this->actingAs($t['master']);

    $this->getJson('/api/v1/agent/panel/overview')->assertOk()
        ->assertJsonPath('data.level', 'master')
        ->assertJsonPath('data.upline.username', 'tagent')
        ->assertJsonPath('data.my_chips', '1000.00')
        ->assertJsonPath('data.active_agents.total', 0)->assertJsonMissingPath('data.active_agents.silver')
        ->assertJsonPath('data.active_players', 1)->assertJsonPath('data.my_players', 1);

    $players = collect($this->getJson('/api/v1/agent/panel/accounts?kind=players')->assertOk()->json('data'));
    expect($players->pluck('username')->all())->toBe(['pmaster'])
        // Chips can be loaded to the players registered to this agent.
        ->and($players->firstWhere('username', 'pmaster')['can_load'])->toBeTrue();
    // Master Agents recruit no agents.
    expect($this->getJson('/api/v1/agent/panel/accounts?kind=agents')->json('data'))->toBe([]);

    // Nothing outside the tree, upward or sideways.
    foreach (['pother', 'tagent', 'pagent', 'tother', 'tmaster2', 'pmaster2'] as $username) {
        $this->getJson('/api/v1/agent/panel/accounts/'.User::query()->where('username', $username)->value('id'))->assertNotFound();
    }

    // Load Logs: the master's own loads and its downline's, never the outsider's.
    $loads = collect($this->getJson('/api/v1/agent/panel/load-logs?per_page=100')->assertOk()->json('data'));
    expect($loads->pluck('account.username')->unique()->sort()->values()->all())->toBe(['tmaster'])
        ->and($this->getJson('/api/v1/agent/panel/load-logs/'.ChipLoad::query()->where('account_id', $t['other']->id)->value('id'))->status())->toBe(404);
});

test('an agent loads Chips to its own players from the panel, and nothing else', function () {
    Event::fake([PanelUpdated::class]);
    $t = agpTree();
    $this->actingAs($t['master']);

    $this->postJson("/api/v1/agent/panel/accounts/{$t['pMaster']->id}/load", ['amount' => '250', 'idempotency_key' => 'k1'])->assertCreated()
        ->assertJsonPath('data.direction', 'load')->assertJsonPath('data.sender.username', 'tmaster');
    $this->postJson("/api/v1/agent/panel/accounts/{$t['pMaster']->id}/load", ['amount' => '250', 'idempotency_key' => 'k1'])->assertCreated(); // retry: once
    expect(balance($t['pMaster'], Currency::CH, WalletType::Player))->toBe(25_000)
        ->and(balance($t['master'], Currency::CH, WalletType::Allocation))->toBe(75_000);

    // Another Master Agent's player and outsiders are invisible; no overdraft.
    $this->postJson("/api/v1/agent/panel/accounts/{$t['pMaster2']->id}/load", ['amount' => '10'])->assertNotFound();
    $this->postJson("/api/v1/agent/panel/accounts/{$t['pOther']->id}/load", ['amount' => '10'])->assertNotFound();
    $this->postJson("/api/v1/agent/panel/accounts/{$t['master2']->id}/load", ['amount' => '10'])->assertNotFound();
    $this->postJson("/api/v1/agent/panel/accounts/{$t['pMaster']->id}/load", ['amount' => '999999'])->assertStatus(422)->assertJsonPath('error', 'insufficient_balance');

    // Real time: the player, the master and the whole upline are told to refresh.
    Event::assertDispatched(PanelUpdated::class, fn (PanelUpdated $e) => $e->kind === 'load'
        && empty(array_diff([$t['pMaster']->id, $t['master']->id, $t['agent']->id, $t['super']->id], $e->recipients())));
    // Wallet balance changes are signalled too (Team Overview totals), never to outsiders.
    Event::assertDispatched(PanelUpdated::class, fn (PanelUpdated $e) => $e->kind === 'wallet' && in_array($t['agent']->id, $e->recipients(), true) && ! in_array($t['other']->id, $e->recipients(), true));
    // The Incorporator's hierarchy includes its Master Agent's player: it can load it too.
    $this->actingAs($t['agent'])->postJson("/api/v1/agent/panel/accounts/{$t['pMaster']->id}/load", ['amount' => '10'])->assertCreated();
    expect(app(WalletService::class)->reconcile()['ok'])->toBeTrue();
});

test('agents cannot use any Administrator action', function () {
    $t = agpTree();
    $request = ChipLoad::create(['reference' => 'RQX', 'direction' => ChipLoad::REQUEST, 'account_id' => $t['master2']->id, 'account_type' => 'master', 'amount' => 100, 'status' => ChipLoad::PENDING]);
    $pending = app(ReferralService::class)->register(['name' => 'Wait', 'username' => 'waiting', 'email' => 'w@t.test', 'password' => 'secret123'], $t['master']->referral_code, 'player');
    $this->actingAs($t['master']);

    $this->getJson('/api/v1/admin/panel/overview')->assertForbidden();
    $this->getJson('/api/v1/admin/panel/accounts?kind=players')->assertForbidden();
    $this->postJson("/api/v1/admin/panel/accounts/{$t['pMaster']->id}/withdraw", ['amount' => '1'])->assertForbidden();
    $this->postJson("/api/v1/admin/panel/accounts/{$pending->id}/approve")->assertForbidden();
    $this->postJson("/api/v1/admin/panel/load-logs/{$request->id}/approve")->assertForbidden();
    // The agent panel has no such routes at all.
    expect($this->postJson("/api/v1/agent/panel/load-logs/{$request->id}/approve")->status())->toBeIn([404, 405])
        ->and($this->postJson("/api/v1/agent/panel/accounts/{$pending->id}/approve")->status())->toBeIn([404, 405])
        ->and($this->postJson("/api/v1/agent/panel/accounts/{$t['pMaster']->id}/status", ['action' => 'ban', 'reason' => 'x'])->status())->toBeIn([404, 405]);

    // It sees its pending registration, read-only.
    $this->getJson('/api/v1/agent/panel/accounts?kind=pending')->assertOk()->assertJsonPath('data.0.username', 'waiting');
    expect($pending->fresh()->status->value)->toBe('pending')->and($request->fresh()->status)->toBe(ChipLoad::PENDING);

    // Players have no panel.
    $this->actingAs($t['pMaster'])->getJson('/api/v1/agent/panel/overview')->assertForbidden();
});

test('Commission Logs / Commission Withdrawal were removed from the Agent Panel (pages and API); the data stays', function () {
    $t = agpTree();
    $row = fn (User $u, int $amount, int $session) => AgentCommission::create(['agent_id' => $u->agent->id, 'player_id' => $t['pMaster2']->id, 'game_session_id' => $session, 'currency' => 'CH', 'fee_basis' => 1, 'rate_bps' => 1, 'amount' => $amount, 'status' => CommissionStatus::Paid]);
    $row($t['agent'], 100, 1);
    $row($t['master'], 200, 1);
    $row($t['master2'], 300, 1);
    $row($t['other'], 400, 1);
    // Commission to withdraw: the master asks for part of it.
    app(\App\Services\Wallet\LedgerService::class)->transfer(new \App\Services\Wallet\TransferRequest(\App\Enums\TransactionType::CommissionPayment, Currency::CH, null, app(WalletService::class)->for($t['master'], Currency::CH, WalletType::Commission), 5_000));
    app(PayoutService::class)->request($t['master']->agent, Currency::CH, 2_000, $t['master']);
    app(\App\Services\Wallet\LedgerService::class)->transfer(new \App\Services\Wallet\TransferRequest(\App\Enums\TransactionType::CommissionPayment, Currency::CH, null, app(WalletService::class)->for($t['other'], Currency::CH, WalletType::Commission), 5_000));
    app(PayoutService::class)->request($t['other']->agent, Currency::CH, 1_000, $t['other']);

    $this->actingAs($t['master']);
    $this->getJson('/api/v1/agent/panel/commission-logs')->assertNotFound();
    $this->getJson('/api/v1/agent/panel/withdrawals')->assertNotFound();
    $this->get('/agent/commission-logs')->assertNotFound();
    $this->get('/agent/commission-withdrawals')->assertNotFound();

    // Existing records are preserved (the Administrators' API still lists them).
    expect(AgentCommission::query()->count())->toBe(4)->and(\App\Models\AgentPayoutRequest::query()->count())->toBe(2);
    $this->actingAs(superAdmin())->getJson('/api/v1/admin/panel/commission-logs')->assertOk()->assertJsonCount(4, 'data');
});

test('a Master Agent panel has no agents below it but the same overview', function () {
    $t = agpTree();
    $this->actingAs($t['master2'])->getJson('/api/v1/agent/panel/overview')->assertOk()
        ->assertJsonPath('data.level', 'master')->assertJsonPath('data.links.agent', null)
        ->assertJsonPath('data.active_agents.total', 0)->assertJsonPath('data.active_players', 1);
    $this->actingAs($t['master2'])->getJson('/api/v1/agent/panel/accounts?kind=agents')->assertOk()->assertJsonCount(0, 'data');
});

test('an agent withdraws Chips only from its own players, back into its own Chips', function () {
    $t = agpTree();
    $this->actingAs($t['master'])->postJson("/api/v1/agent/panel/accounts/{$t['pMaster']->id}/load", ['amount' => '300'])->assertCreated();

    $this->actingAs($t['master'])->postJson("/api/v1/agent/panel/accounts/{$t['pMaster']->id}/withdraw", ['amount' => '120', 'idempotency_key' => 'w1'])->assertCreated()
        ->assertJsonPath('data.direction', 'withdraw');
    $this->actingAs($t['master'])->postJson("/api/v1/agent/panel/accounts/{$t['pMaster']->id}/withdraw", ['amount' => '120', 'idempotency_key' => 'w1'])->assertCreated(); // once
    expect(balance($t['pMaster'], Currency::CH, WalletType::Player))->toBe(18_000)
        ->and(balance($t['master'], Currency::CH, WalletType::Allocation))->toBe(82_000);

    $this->actingAs($t['master'])->postJson("/api/v1/agent/panel/accounts/{$t['pMaster']->id}/withdraw", ['amount' => '999'])->assertStatus(422)->assertJsonPath('error', 'insufficient_balance');
    $this->actingAs($t['master'])->postJson("/api/v1/agent/panel/accounts/{$t['pMaster2']->id}/withdraw", ['amount' => '1'])->assertNotFound();
    // A Master Agent cannot touch its Incorporator (upline).
    $this->actingAs($t['master'])->postJson("/api/v1/agent/panel/accounts/{$t['agent']->id}/withdraw", ['amount' => '1'])->assertNotFound();
    $this->actingAs($t['master'])->postJson("/api/v1/agent/panel/accounts/{$t['pOther']->id}/withdraw", ['amount' => '1'])->assertNotFound();
    $this->actingAs($t['master'])->postJson("/api/v1/agent/panel/accounts/{$t['master2']->id}/withdraw", ['amount' => '1'])->assertNotFound();
    expect(app(WalletService::class)->reconcile()['ok'])->toBeTrue();
});

test('Admin Reset Password: Super Admin and Administrators reset agent and player passwords; nobody else', function () {
    $t = agpTree();
    $admin = User::factory()->create(['role' => 'admin']);
    $body = ['password' => 'newpass123', 'password_confirmation' => 'newpass123'];
    $t['pMaster']->createToken('phone');

    // Validation: confirmation and strength.
    $this->actingAs($t['super'])->putJson("/api/v1/admin/panel/accounts/{$t['pMaster']->id}/password", ['password' => 'newpass123', 'password_confirmation' => 'other123'])->assertStatus(422)->assertJsonValidationErrors('password');
    $this->actingAs($t['super'])->putJson("/api/v1/admin/panel/accounts/{$t['pMaster']->id}/password", ['password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422);

    $this->actingAs($t['super'])->putJson("/api/v1/admin/panel/accounts/{$t['pMaster']->id}/password", $body)->assertOk()
        ->assertJsonMissingPath('data.password');
    expect(\Illuminate\Support\Facades\Hash::check('newpass123', $t['pMaster']->fresh()->password))->toBeTrue()
        ->and($t['pMaster']->fresh()->password)->not->toBe('newpass123')
        ->and($t['pMaster']->tokens()->count())->toBe(0);
    $this->postJson('/api/v1/auth/login', ['username' => 'pmaster', 'password' => 'newpass123'])->assertOk();
    $log = \App\Models\AuditLog::query()->where('action', 'user.password_reset')->latest('id')->first();
    expect($log->actor_id ?? $log->user_id)->toBe($t['super']->id)->and($log->created_at)->not->toBeNull()
        ->and(json_encode($log->toArray()))->not->toContain('newpass123');

    // Administrators may reset agents (any level) too.
    $this->actingAs($admin)->putJson("/api/v1/admin/panel/accounts/{$t['master2']->id}/password", $body)->assertOk();
    // Never administrators or Super Admins; never by agents or players.
    $this->actingAs($admin)->putJson("/api/v1/admin/panel/accounts/{$t['super']->id}/password", $body)->assertForbidden();
    $this->actingAs($t['agent'])->putJson("/api/v1/admin/panel/accounts/{$t['pAgent']->id}/password", $body)->assertForbidden();
    $this->actingAs($t['pAgent'])->putJson("/api/v1/admin/panel/accounts/{$t['pMaster']->id}/password", $body)->assertForbidden();
    expect($this->actingAs($t['agent'])->putJson("/api/v1/agent/panel/accounts/{$t['pAgent']->id}/password", $body)->status())->toBeIn([404, 405]);

    // Search for the Reset Password page: every agent and player, any status.
    $this->actingAs($t['super'])->getJson('/api/v1/admin/panel/accounts?kind=all&q=tmaster2')->assertOk()->assertJsonPath('data.0.username', 'tmaster2');
});

test('an Incorporator loads and withdraws Chips for its Master Agents and downline players: real ledger transfers', function () {
    $t = agpTree();
    $this->actingAs($t['agent']);

    // Agents page: every Master Agent is actionable; the list carries the Incorporator's own Chips.
    $agents = $this->getJson('/api/v1/agent/panel/accounts?kind=agents')->assertOk()->assertJsonPath('meta.my_chips', '1000.00');
    expect(collect($agents->json('data'))->pluck('can_load', 'username')->all())->toBe(['tmaster2' => true, 'tmaster' => true]);
    // Active Players page: its own player and its Master Agents' players.
    expect(collect($this->getJson('/api/v1/agent/panel/accounts?kind=players')->json('data'))->pluck('can_load', 'username')->sortKeys()->all())
        ->toBe(['pagent' => true, 'pmaster' => true, 'pmaster2' => true]);

    // Load a Master Agent: Incorporator allocation wallet → Master Agent allocation wallet, once per key.
    $this->postJson("/api/v1/agent/panel/accounts/{$t['master']->id}/load", ['amount' => '300', 'idempotency_key' => 'L1'])->assertCreated()
        ->assertJsonPath('data.direction', 'load')->assertJsonPath('data.account.username', 'tmaster')->assertJsonPath('data.sender.username', 'tagent');
    $this->postJson("/api/v1/agent/panel/accounts/{$t['master']->id}/load", ['amount' => '300', 'idempotency_key' => 'L1'])->assertCreated(); // double click
    expect(balance($t['agent'], Currency::CH, WalletType::Allocation))->toBe(70_000)
        ->and(balance($t['master'], Currency::CH, WalletType::Allocation))->toBe(130_000);

    $tx = ChipLoad::query()->where('account_id', $t['master']->id)->where('direction', ChipLoad::LOAD)->where('sender_id', $t['agent']->id)->sole()->transaction;
    expect($tx->reference)->not->toBeEmpty()
        ->and((int) $tx->source_balance_before)->toBe(100_000)->and((int) $tx->source_balance_after)->toBe(70_000)
        ->and((int) $tx->destination_balance_before)->toBe(100_000)->and((int) $tx->destination_balance_after)->toBe(130_000);

    // Withdraw from a Master Agent back into the Incorporator's Chips; never more than it holds.
    $this->postJson("/api/v1/agent/panel/accounts/{$t['master']->id}/withdraw", ['amount' => '50', 'idempotency_key' => 'W1'])->assertCreated()->assertJsonPath('data.direction', 'withdraw');
    $this->postJson("/api/v1/agent/panel/accounts/{$t['master']->id}/withdraw", ['amount' => '50', 'idempotency_key' => 'W1'])->assertCreated();
    $this->postJson("/api/v1/agent/panel/accounts/{$t['master']->id}/withdraw", ['amount' => '99999'])->assertStatus(422)->assertJsonPath('error', 'insufficient_balance');
    expect(balance($t['agent'], Currency::CH, WalletType::Allocation))->toBe(75_000)
        ->and(balance($t['master'], Currency::CH, WalletType::Allocation))->toBe(125_000);

    // A player under a Master Agent: load into the player wallet, then withdraw part of it.
    $this->postJson("/api/v1/agent/panel/accounts/{$t['pMaster2']->id}/load", ['amount' => '40'])->assertCreated();
    $this->postJson("/api/v1/agent/panel/accounts/{$t['pMaster2']->id}/withdraw", ['amount' => '15'])->assertCreated();
    expect(balance($t['pMaster2'], Currency::CH, WalletType::Player))->toBe(2_500)
        ->and(balance($t['agent'], Currency::CH, WalletType::Allocation))->toBe(72_500);

    // Over the Incorporator's own Chips, zero and negative amounts are refused; nothing moves.
    $this->postJson("/api/v1/agent/panel/accounts/{$t['pAgent']->id}/load", ['amount' => '1000'])->assertStatus(422)->assertJsonPath('error', 'insufficient_balance');
    $this->postJson("/api/v1/agent/panel/accounts/{$t['pAgent']->id}/load", ['amount' => '0'])->assertStatus(422);
    $this->postJson("/api/v1/agent/panel/accounts/{$t['pAgent']->id}/load", ['amount' => '-5'])->assertStatus(422);
    expect(balance($t['pAgent'], Currency::CH, WalletType::Player))->toBe(0);

    // Outside the hierarchy: another Incorporator and its player, the Super Admin, itself.
    foreach ([$t['other'], $t['pOther'], $t['super'], $t['agent']] as $outsider) {
        $this->postJson("/api/v1/agent/panel/accounts/{$outsider->id}/load", ['amount' => '1'])->assertNotFound();
        $this->postJson("/api/v1/agent/panel/accounts/{$outsider->id}/withdraw", ['amount' => '1'])->assertNotFound();
    }

    // The detail view: profile, balance, activity and the transactions just made.
    $this->getJson("/api/v1/agent/panel/accounts/{$t['master']->id}")->assertOk()
        ->assertJsonPath('data.username', 'tmaster')->assertJsonPath('data.chips', '1250.00')->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.transactions.0.direction', 'out')->assertJsonStructure(['data' => ['registered_at', 'last_login_at', 'last_seen_at', 'games_played']]);

    expect(app(WalletService::class)->reconcile()['ok'])->toBeTrue();
});

test('an Incorporator cannot move Chips for inactive accounts in its downline', function () {
    $t = agpTree();
    $t['master']->forceFill(['status' => 'suspended'])->save();

    $this->actingAs($t['agent'])->postJson("/api/v1/agent/panel/accounts/{$t['master']->id}/load", ['amount' => '1'])->assertStatus(409);
    $this->actingAs($t['agent'])->postJson("/api/v1/agent/panel/accounts/{$t['master']->id}/withdraw", ['amount' => '1'])->assertStatus(409);
    expect(collect($this->actingAs($t['agent'])->getJson('/api/v1/agent/panel/accounts?kind=agents')->json('data'))->firstWhere('username', 'tmaster')['can_load'])->toBeFalse();
});