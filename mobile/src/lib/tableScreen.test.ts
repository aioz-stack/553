import { describe, expect, it } from 'vitest';
import { lobbyNotStarted, tableScreen } from './tableScreen';

const lobby = (status: string) => ({ id: 46, status, room: { id: 52, is_lobby: true } }) as Parameters<typeof tableScreen>[0];
const classic = (status: string) => ({ id: 7, status, room: { id: 3, is_lobby: false } }) as Parameters<typeof tableScreen>[0];

describe('tableScreen: the screen follows the server table status only', () => {
  it('a lobby before its match starts (waiting, confirming seats, Start, countdown) stays in the lobby room', () => {
    for (const status of ['WAITING_FOR_PLAYERS', 'READY']) {
      expect(lobbyNotStarted(lobby(status))).toBe(true);
      expect(tableScreen(lobby(status))).toBe('/lobby/room/?id=52');
    }
  });

  it('a started or finished lobby match opens the game screen (it restores betting, dealing, arranging, results)', () => {
    for (const status of ['IN_GAME', 'CLOSED']) {
      expect(lobbyNotStarted(lobby(status))).toBe(false);
      expect(tableScreen(lobby(status))).toBe('/play/?table=46');
    }
  });

  it('classic rooms always use the game screen (their waiting room is part of it)', () => {
    for (const status of ['WAITING_FOR_PLAYERS', 'READY', 'IN_GAME']) {
      expect(tableScreen(classic(status))).toBe('/play/?table=7');
    }
  });
});
