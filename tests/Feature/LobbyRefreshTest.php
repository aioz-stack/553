<?php

use App\Enums\TableStatus;
use App\Models\GamePlayer;
use App\Models\GameRoom;
use App\Models\GameSession;
use App\Models\GameTable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(RolesAndPermissionsSeeder::class));

/*
 * A browser refresh re-reads the lobby (GET /lobbies/{id}), the player's current seat
 * (GET /tables/current) and the table (GET /tables/{id}). The client picks its screen only
 * from the table status these return (mobile lib/tableScreen): a lobby that is WAITING_FOR_PLAYERS /
 * READY stays in the lobby; only IN_GAME opens the game screen. Re-reading never changes anything.
 */

/** Everything a refresh reads, for one player. */
function refreshAs($test, $user, array $room): array
{
    $lobby = $test->actingAs($user, 'sanctum')->getJson("/api/v1/lobbies/{$room['id']}")->assertOk()->json('data');
    $current = $test->actingAs($user, 'sanctum')->getJson('/api/v1/tables/current')->assertOk()->json('data');
    $table = $test->actingAs($user, 'sanctum')->getJson("/api/v1/tables/{$room['table_id']}")->assertOk()->json('data');

    return compact('lobby', 'current', 'table');
}

/** The seat rows that must survive any number of refreshes. */
function seatRows(int $tableId): array
{
    return GamePlayer::query()->where('game_table_id', $tableId)->orderBy('seat')
        ->get(['user_id', 'seat', 'seat_confirmed', 'is_ready'])->map->only(['user_id', 'seat', 'seat_confirmed', 'is_ready'])->all();
}

test('refresh while Waiting for Players / Confirming Seats: the server says not started, and nothing changes', function () {
    $owner = lbPlayer();
    $room = lbCreate($this, $owner)->assertCreated()->json('data');
    $guest = lbPlayer();
    $this->actingAs($guest, 'sanctum')->postJson("/api/v1/lobbies/{$room['id']}/join")->assertCreated();
    // The owner confirms; the guest still holds a reserved (unconfirmed) seat: Confirming Seats.
    $this->actingAs($owner, 'sanctum')->postJson("/api/v1/lobbies/{$room['id']}/seat", ['seat' => 1])->assertOk();
    $before = seatRows($room['table_id']);

    foreach ([$owner, $guest, $owner, $guest] as $u) { // several refreshes, both players
        $r = refreshAs($this, $u, $room);
        expect($r['lobby']['table_status'])->toBe('WAITING_FOR_PLAYERS')->and($r['lobby']['is_seated'])->toBeTrue()
            ->and($r['current']['id'])->toBe($room['table_id'])->and($r['current']['status'])->not->toBe('IN_GAME')
            ->and($r['current']['room']['is_lobby'])->toBeTrue()->and($r['current']['room']['id'])->toBe($room['id'])
            ->and($r['table']['status'])->not->toBe('IN_GAME')->and($r['table']['room']['is_lobby'])->toBeTrue();
    }

    // No seat lost, nobody marked ready, no duplicate seat, no second table, no game session.
    expect(seatRows($room['table_id']))->toBe($before)
        ->and(GameTable::query()->where('game_room_id', $room['id'])->count())->toBe(1)
        ->and(GameSession::query()->count())->toBe(0)
        ->and(GameTable::query()->find($room['table_id'])->status)->not->toBe(TableStatus::InGame);
});

test('refresh after every seat is confirmed, during Start and the countdown: still the lobby, the countdown keeps its end time', function () {
    [$owner, $room, $others] = lbFull($this);
    foreach ([$owner, ...$others] as $p) {
        $this->actingAs($p, 'sanctum')->postJson("/api/v1/lobbies/{$room['id']}/start")->assertOk();
    }
    $endsAt = refreshAs($this, $owner, $room)['lobby']['countdown_ends_at'];
    expect($endsAt)->not->toBeNull();

    // Everyone refreshes at once, just before the game starts.
    foreach ([$owner, ...$others] as $p) {
        $r = refreshAs($this, $p, $room);
        expect($r['lobby']['table_status'])->not->toBe('IN_GAME')->and($r['lobby']['countdown_ends_at'])->toBe($endsAt)
            ->and($r['current']['status'])->not->toBe('IN_GAME');
    }
    expect(GameSession::query()->count())->toBe(0);
});

test('refresh once the match has started: every player is told IN_GAME, the same session and phase, no second deal', function () {
    [$owner, $room, $others] = lbFull($this);
    $table = lbStart($this, [$owner, ...$others], $room);
    expect($table->status)->toBe(TableStatus::InGame);
    $sessionId = $table->current_session_id;
    $phase = GameSession::query()->find($sessionId)->status;

    foreach ([$owner, ...$others, $owner] as $p) {
        $r = refreshAs($this, $p, $room);
        expect($r['lobby']['table_status'])->toBe('IN_GAME')->and($r['current']['status'])->toBe('IN_GAME')
            ->and($r['current']['room']['is_lobby'])->toBeTrue()->and($r['table']['status'])->toBe('IN_GAME');
    }

    // Refreshing restored the same game: no new session, no reshuffle, the phase unchanged.
    $table->refresh();
    expect($table->current_session_id)->toBe($sessionId)
        ->and(GameSession::query()->count())->toBe(1)
        ->and(GameSession::query()->find($sessionId)->status)->toBe($phase);
});

test('classic rooms are not lobbies (their own waiting room lives on the game screen)', function () {
    $room = GameRoom::factory()->create();
    $u = lbPlayer();
    $this->actingAs($u, 'sanctum')->postJson("/api/v1/rooms/{$room->id}/join")->assertSuccessful();
    $this->actingAs($u, 'sanctum')->getJson('/api/v1/tables/current')->assertOk()->assertJsonPath('data.room.is_lobby', false);
});
