<?php

use App\Exceptions\BusinessRuleException;
use App\Models\GameBet;
use App\Models\GameCard;
use App\Models\GamePlayer;
use App\Models\GameSession;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Game\BankerMatchService;
use App\Services\Game\TableService;
use App\Services\Wallet\WalletService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

// Leave Game only in the Betting Phase, before pressing READY (BankerMatchService::leaveBlock / assertCanLeave).

const LEAVE_BLOCKED_MSG = 'You cannot leave the game once the betting phase has ended. Please wait until the round is complete.';

/** A started four-player lobby match, in its first Betting Phase: [table, session, banker, non-bankers]. */
function lrMatch($test): array
{
    [$owner, $room, $others] = lbFull($test, ['min_entry' => 100]);
    $players = [$owner, ...$others];
    $table = lbStart($test, $players, $room);
    $session = GameSession::query()->findOrFail($table->fresh()->current_session_id);
    $banker = User::find($session->banker_user_id);

    return [$table, $session, $banker, collect($players)->reject(fn ($u) => $u->id === $banker->id)->values()->all()];
}

test('Betting Phase before READY: Leave is enabled and works, a placed bet is refunded, and the leaver is not dealt in', function () {
    [$table, $session, $banker, [$a, $b, $c]] = lrMatch($this);
    expect($session->status->value)->toBe('BETTING');
    $chips = fn (User $u) => app(WalletService::class)->for($u, $session->currency)->balance;
    $before = [$chips($a), $chips($banker)];

    app(BankerMatchService::class)->placeBet($a, $session->fresh(), $session->config['min_bet']);
    $this->actingAs($a, 'sanctum')->getJson("/api/v1/tables/{$table->id}")->assertOk()
        ->assertJsonPath('data.leave.allowed', true)->assertJsonPath('data.leave.reason', null);
    $this->actingAs($a, 'sanctum')->postJson("/api/v1/tables/{$table->id}/leave")->assertOk();

    // Their bet and the banker's cover are back; the seat is free.
    expect(GamePlayer::query()->where('game_table_id', $table->id)->where('user_id', $a->id)->exists())->toBeFalse()
        ->and([$chips($a), $chips($banker)])->toBe($before)
        ->and(GameBet::query()->where('game_session_id', $session->id)->where('user_id', $a->id)->exists())->toBeFalse();

    // Double exit: nothing more happens.
    $this->actingAs($a, 'sanctum')->postJson("/api/v1/tables/{$table->id}/leave")->assertNotFound();

    // The others bet and press READY; the round is dealt without the leaver.
    foreach ([$b, $c] as $u) {
        app(BankerMatchService::class)->placeBet($u, $session->fresh(), $session->config['min_bet']);
    }
    readyRound($session);
    expect($session->fresh()->status->value)->toBe('ARRANGING')
        ->and(GameCard::query()->where('game_session_id', $session->id)->where('user_id', $a->id)->exists())->toBeFalse()
        ->and(app(WalletService::class)->reconcile()['ok'])->toBeTrue();
});

test('after pressing READY: leaving is refused for players and the banker, nothing refunded', function () {
    [$table, $session, $banker, [$a]] = lrMatch($this);
    $match = app(BankerMatchService::class);
    $match->placeBet($a, $session->fresh(), $session->config['min_bet']);
    $match->markReady($a, $session->fresh());
    $match->markReady($banker, $session->fresh());
    $before = WalletTransaction::query()->count();

    foreach ([$a, $banker] as $u) {
        $this->actingAs($u, 'sanctum')->postJson("/api/v1/tables/{$table->id}/leave")->assertStatus(409)
            ->assertJsonPath('error', 'leave_not_allowed')->assertJsonPath('message', BankerMatchService::LEAVE_AFTER_READY);
        $this->actingAs($u, 'sanctum')->getJson("/api/v1/tables/{$table->id}")->assertJsonPath('data.leave.allowed', false);
    }
    expect(WalletTransaction::query()->count())->toBe($before)
        ->and(GameBet::query()->where('game_session_id', $session->id)->count())->toBe(1);
});

test('after the Betting Phase: every leave is refused with the message, the seat and the round untouched', function () {
    [$table, $session, $banker, $others] = lrMatch($this);
    foreach ($others as $u) {
        app(BankerMatchService::class)->placeBet($u, $session->fresh(), $session->config['min_bet']);
    }
    readyRound($session);
    expect($session->fresh()->status->value)->toBe('ARRANGING');

    foreach ([...$others, $banker] as $u) {
        $this->actingAs($u, 'sanctum')->postJson("/api/v1/tables/{$table->id}/leave")->assertStatus(409)
            ->assertJsonPath('error', 'leave_not_allowed')->assertJsonPath('message', LEAVE_BLOCKED_MSG);
        expect(GamePlayer::query()->where('game_table_id', $table->id)->where('user_id', $u->id)->exists())->toBeTrue();
    }
    expect($session->fresh()->status->value)->toBe('ARRANGING');
});

test('a stale Betting Phase (deadline passed, not yet closed) is already over', function () {
    [$table, $session, , [$a]] = lrMatch($this);
    $this->travelTo($session->betting_deadline->addSecond());
    $session->refresh();
    expect($session->status->value)->toBe('BETTING');
    // The request itself (not the clock tick) must refuse: call the service directly.
    expect(fn () => app(TableService::class)->leave($a, $table->fresh()))->toThrow(BusinessRuleException::class, 'betting phase has ended');
});

test('the banker may leave before READY even with bets placed: that round is void, every bet refunded, a new round starts', function () {
    [$table, $session, $banker, [$a]] = lrMatch($this);
    $chips = fn (User $u) => app(WalletService::class)->for($u, $session->currency)->balance;
    $before = [$chips($a), $chips($banker)];
    app(BankerMatchService::class)->placeBet($a, $session->fresh(), $session->config['min_bet']);

    $this->actingAs($banker, 'sanctum')->postJson("/api/v1/tables/{$table->id}/leave")->assertOk();

    expect($session->fresh()->status->value)->toBe('CANCELLED')->and($session->fresh()->cancel_reason)->toBe('banker_left');
    $next = GameSession::query()->findOrFail($table->fresh()->current_session_id);
    expect($next->id)->not->toBe($session->id)
        ->and($next->status->value)->toBe('BETTING')
        ->and($next->banker_user_id)->not->toBe($banker->id)
        ->and($table->fresh()->rounds_played)->toBe(0)
        ->and([$chips($a), $chips($banker)])->toBe($before)
        ->and(app(WalletService::class)->reconcile()['ok'])->toBeTrue();
});
