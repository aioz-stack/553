import type { TableState } from './types';

/**
 * Which screen a table belongs on, decided only by the server's table status (never by a stored
 * route, a cached phase or merely having a seat):
 *
 *  - a Multiplayer Lobby whose match has not started (WAITING_FOR_PLAYERS / READY: choosing,
 *    confirming seats, pressing Start, the countdown) → the lobby room (Choose Your Seat);
 *  - everything else (the match is IN_GAME: betting, ready, shuffling, dealing, arranging, reveal,
 *    results, between rounds; or it has ended) → the game screen, which restores the exact phase
 *    from the server.
 */
export function lobbyNotStarted(table: Pick<TableState, 'status' | 'room'>): boolean {
  return !!table.room.is_lobby && (table.status === 'WAITING_FOR_PLAYERS' || table.status === 'READY');
}

export function tableScreen(table: Pick<TableState, 'id' | 'status' | 'room'>): string {
  return lobbyNotStarted(table) ? `/lobby/room/?id=${table.room.id}` : `/play/?table=${table.id}`;
}
