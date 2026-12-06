<?php

use App\Enums\Currency;
use App\Events\Game\GameEvents;
use App\Events\Game\TableEvent;
use App\Events\Game\UserEvent;
use App\Models\GameBet;
use App\Models\GameCard;
use App\Models\GamePlayer;
use App\Models\GameSession;
use App\Models\User;
use App\Services\Game\BankerMatchService;
use App\Services\Wallet\WalletService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

// Betting Phase: 2-minute server countdown, READY (bet first, once, irreversible; the banker too),
// removal of anyone not READY at 0, and the match ending below 2 players.

/** A started lobby match with $n players, in its first Betting Phase: [table, session, banker, non-bankers]. */
function brMatch($test, int $n = 4): array
{
    [$owner, $room, $others] = lbFull($test, ['min_entry' => 100]);
    $players = [$owner, ...array_slice($others, 0, $n - 1)];
    if ($n < 4) {
        foreach (array_slice($others, $n - 1) as $extra) {
            $test->actingAs($extra, 'sanctum')->postJson("/api/v1/tables/{$room['table_id']}/leave");
        }
    }
    $table = lbStart($test, $players, $room);
    $session = GameSession::query()->findOrFail($table->fresh()->current_session_id);
    $banker = User::find($session->banker_user_id);

    return [$table, $session, $banker, collect($players)->reject(fn ($u) => $u->id === $banker->id)->values()->all()];
}

function brBet(GameSession $session, User $u): void
{
    app(BankerMatchService::class)->placeBet($u, $session->fresh(), $session->config['min_bet']);
}

function brChips(User $u): int
{
    return (int) app(WalletService::class)->for($u, Currency::CH)->balance;
}

test('every Betting Phase is a 2-minute server countdown that a refresh or reconnect never restarts', function () {
    [$table, $session, , [$a]] = brMatch($this);

    expect($session->status->value)->toBe('BETTING')
        ->and((int) $session->config['betting_seconds'])->toBe(120)
        ->and((int) round($session->created_at->diffInSeconds($session->betting_deadline, true)))->toBe(120);

    $first = $this->actingAs($a, 'sanctum')->getJson("/api/v1/games/{$session->id}")->assertOk()->json('data');
    expect($first['betting_seconds_remaining'])->toBeGreaterThanOrEqual(119)->and($first['server_time'])->not->toBeNull();

    $this->travel(50)->seconds();
    // Heartbeat / reconnect, then a fresh read: same deadline, 50 s less.
    $this->actingAs($a, 'sanctum')->postJson("/api/v1/tables/{$table->id}/heartbeat");
    $later = $this->actingAs($a, 'sanctum')->getJson("/api/v1/games/{$session->id}")->assertOk()->json('data');
    expect($later['betting_deadline'])->toBe($first['betting_deadline'])
        ->and($later['betting_seconds_remaining'])->toBeLessThanOrEqual(70)->toBeGreaterThanOrEqual(69);
});

test('READY: a player needs a bet first; once only, never undone; the bet is then locked', function () {
    [$table, $session, , [$a]] = brMatch($this);

    $this->actingAs($a, 'sanctum')->getJson("/api/v1/games/{$session->id}")->assertJsonPath('data.can_ready', false)->assertJsonPath('data.must_ready', true);
    $this->actingAs($a, 'sanctum')->postJson("/api/v1/games/{$session->id}/ready")->assertStatus(422)->assertJsonPath('error', 'bet_required');

    brBet($session, $a);
    $this->actingAs($a, 'sanctum')->getJson("/api/v1/games/{$session->id}")->assertJsonPath('data.can_ready', true);
    $this->actingAs($a, 'sanctum')->postJson("/api/v1/games/{$session->id}/ready")->assertOk()
        ->assertJsonPath('data.my_ready', true)->assertJsonPath('data.can_ready', false)->assertJsonPath('data.status', 'BETTING');

    $this->actingAs($a, 'sanctum')->postJson("/api/v1/games/{$session->id}/ready")->assertStatus(409)->assertJsonPath('error', 'already_ready');
    $this->actingAs($a, 'sanctum')->postJson("/api/v1/games/{$session->id}/bet", ['amount' => '10.00'])->assertStatus(409);
    expect(DB::table('game_round_readies')->where('game_session_id', $session->id)->count())->toBe(1);
});

test('the banker presses READY too (no bet needed); READY is broadcast and shown live to everyone', function () {
    [$table, $session, $banker, [$a, $b]] = brMatch($this);
    Event::fake([TableEvent::class]);

    $this->actingAs($banker, 'sanctum')->getJson("/api/v1/games/{$session->id}")->assertJsonPath('data.can_ready', true)->assertJsonPath('data.can_bet', false);
    $this->actingAs($banker, 'sanctum')->postJson("/api/v1/games/{$session->id}/ready")->assertOk();

    Event::assertDispatched(TableEvent::class, fn (TableEvent $e) => $e->name === GameEvents::PLAYER_ROUND_READY
        && $e->payload['user_id'] === $banker->id && $e->payload['ready_count'] === 1 && $e->payload['ready_required'] === 4);

    $seen = $this->actingAs($b, 'sanctum')->getJson("/api/v1/games/{$session->id}")->json('data');
    expect(collect($seen['players'])->firstWhere('user_id', $banker->id)['round_ready'])->toBeTrue()
        ->and(collect($seen['players'])->firstWhere('user_id', $a->id)['round_ready'])->toBeFalse()
        ->and($seen['ready_count'])->toBe(1)->and($seen['ready_required'])->toBe(4);
});

test('when everyone in the round is READY the round is dealt at once, before the countdown ends', function () {
    [$table, $session, $banker, $others] = brMatch($this);
    foreach ($others as $u) {
        brBet($session, $u);
        app(BankerMatchService::class)->markReady($u, $session->fresh());
    }
    expect($session->fresh()->status->value)->toBe('BETTING'); // the banker is not READY yet

    app(BankerMatchService::class)->markReady($banker, $session->fresh());
    expect($session->fresh()->status->value)->toBe('ARRANGING')
        ->and($session->fresh()->betting_deadline->isFuture())->toBeTrue()
        ->and(GameCard::query()->where('game_session_id', $session->id)->count())->toBe(4);
});

test('at 0, everyone not READY is removed from the table (bet refunded) and told why; the rest are dealt', function () {
    [$table, $session, $banker, [$a, $b, $c]] = brMatch($this);
    $match = app(BankerMatchService::class);
    brBet($session, $a);
    $match->markReady($a, $session->fresh());
    brBet($session, $b);          // bet but never READY
    $match->markReady($banker, $session->fresh());
    $before = [brChips($b), brChips($banker)];
    $bBet = GameBet::query()->where('game_session_id', $session->id)->where('user_id', $b->id)->sole();
    Event::fake([TableEvent::class, UserEvent::class]);

    // READY after the countdown is refused.
    $this->travelTo($session->betting_deadline->addSecond());
    $this->actingAs($b, 'sanctum')->postJson("/api/v1/games/{$session->id}/ready")->assertStatus(409)->assertJsonPath('error', 'betting_closed');

    $match->closeBetting($session->fresh());
    $match->closeBetting($session->fresh()); // the job and the sweep may both fire: nothing more happens

    foreach ([$b, $c] as $u) {
        expect(GamePlayer::query()->where('game_table_id', $table->id)->where('user_id', $u->id)->exists())->toBeFalse();
        Event::assertDispatched(UserEvent::class, fn (UserEvent $e) => $e->userId === $u->id && $e->name === GameEvents::PLAYER_KICKED && $e->payload['message'] === BankerMatchService::KICKED_MESSAGE);
        Event::assertDispatched(TableEvent::class, fn (TableEvent $e) => $e->name === GameEvents::PLAYER_LEFT && $e->payload['user_id'] === $u->id && $e->payload['reason'] === 'not_ready');
    }
    // $b's 2× reserve and the banker's cover for it came back exactly once.
    expect(brChips($b))->toBe($before[0] + $bBet->reserve)
        ->and(brChips($banker))->toBe($before[1] + $bBet->reserve)
        ->and($session->fresh()->status->value)->toBe('ARRANGING')
        ->and(GameCard::query()->where('game_session_id', $session->id)->pluck('user_id')->sort()->values()->all())->toBe(collect([$a->id, $banker->id])->sort()->values()->all())
        ->and(app(WalletService::class)->reconcile()['ok'])->toBeTrue();
});

test('a banker who is not READY at 0 is removed too: the round is void, every bet refunded, the next round starts', function () {
    [$table, $session, $banker, [$a, $b]] = brMatch($this);
    $match = app(BankerMatchService::class);
    $before = brChips($a);
    brBet($session, $a);
    $match->markReady($a, $session->fresh());
    brBet($session, $b);
    $match->markReady($b, $session->fresh());

    $this->travelTo($session->betting_deadline->addSecond());
    $match->closeBetting($session->fresh());

    $next = GameSession::query()->findOrFail($table->fresh()->current_session_id);
    expect($session->fresh()->status->value)->toBe('CANCELLED')->and($session->fresh()->cancel_reason)->toBe('banker_not_ready')
        ->and(GamePlayer::query()->where('game_table_id', $table->id)->where('user_id', $banker->id)->exists())->toBeFalse()
        ->and(brChips($a))->toBe($before)
        ->and($next->id)->not->toBe($session->id)->and($next->status->value)->toBe('BETTING')
        ->and($table->fresh()->rounds_played)->toBe(0)
        ->and(app(WalletService::class)->reconcile()['ok'])->toBeTrue();
});

test('when the removals leave fewer than 2 players the game ends automatically', function () {
    [$table, $session, $banker, [$a]] = brMatch($this, 2);
    app(BankerMatchService::class)->markReady($banker, $session->fresh());   // $a never bets or presses READY

    $this->travelTo($session->betting_deadline->addSecond());
    app(BankerMatchService::class)->closeBetting($session->fresh());

    expect($table->fresh()->status->value)->toBe('CLOSED')
        ->and($table->fresh()->end_reason)->toBe('not_enough_players')
        ->and($session->fresh()->status->value)->toBe('CANCELLED');

    // Nobody pressed READY at all: same result.
    [$table2, $session2] = brMatch($this, 2);
    $this->travelTo($session2->betting_deadline->addSecond());
    app(BankerMatchService::class)->closeBetting($session2->fresh());
    expect($table2->fresh()->status->value)->toBe('CLOSED')->and(GamePlayer::query()->where('game_table_id', $table2->id)->count())->toBe(0);
});

test('only players in the round can press READY, and only for themselves', function () {
    [$table, $session, , [$a]] = brMatch($this);
    $outsider = User::factory()->player()->create();

    $this->actingAs($outsider, 'sanctum')->postJson("/api/v1/games/{$session->id}/ready")->assertForbidden();
    brBet($session, $a);
    $this->actingAs($a, 'sanctum')->postJson("/api/v1/games/{$session->id}/ready")->assertOk();
    expect(app(BankerMatchService::class)->readyIds($session))->toBe([$a->id]);
});
