import { render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/*
 * Refresh / deep link into the game screen (/play/?table=ID): the screen comes from the server's
 * table status. A lobby still choosing or confirming seats goes back to the lobby room and the game
 * table is never shown; a started match shows the game table (which restores its phase).
 */

const replace = vi.fn();
let tableState: { table: object | null } = { table: null };

vi.mock('next/navigation', () => ({ useRouter: () => ({ replace, push: vi.fn(), back: vi.fn() }), usePathname: () => '/play/' }));
vi.mock('@/lib/auth', () => ({ useAuth: () => ({ user: { id: 5, name: 'Pat' } }) }));
vi.mock('@/lib/useBalance', () => ({ useBalance: () => ({ chips: '100.00' }) }));
vi.mock('@/lib/hooks', async (orig) => ({ ...(await orig<object>()), useQueryParam: () => '46' }));
vi.mock('@/lib/sound', () => ({ play: vi.fn(), useSound: () => [true, vi.fn()] }));
vi.mock('@/lib/api', () => ({ api: vi.fn(), errorText: (e: Error) => e.message }));
vi.mock('@/lib/useTable', () => ({
  useTable: () => ({ table: tableState.table, session: null, error: null, live: true, refresh: vi.fn(), removed: false, kicked: null, clockOffset: 0 }),
  useSecondsLeft: () => 0,
}));
vi.mock('@/components/table/MultiplayerTable', () => ({ default: () => <div data-testid="game-table">game table</div> }));
vi.mock('@/components/ui', async (orig) => ({ ...(await orig<object>()), Screen: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));

import Play from './page';

const lobbyTable = (status: string) => ({ id: 46, status, game_mode: 'round_bank', players: [], room: { id: 52, name: 'Lobby', currency: 'CH', is_lobby: true } });

describe('Game screen after a refresh', () => {
  beforeEach(() => {
    replace.mockReset();
  });

  it('a lobby still Confirming Seats returns to the lobby room and never shows the game table', async () => {
    for (const status of ['WAITING_FOR_PLAYERS', 'READY']) {
      replace.mockReset();
      tableState = { table: lobbyTable(status) };
      const { unmount } = render(<Play />);
      expect(screen.getByRole('status', { name: 'Returning to your lobby' })).toBeInTheDocument();
      expect(screen.queryByTestId('game-table')).toBeNull();
      await waitFor(() => expect(replace).toHaveBeenCalledWith('/lobby/room/?id=52'));
      unmount();
    }
  });

  it('a started match (IN_GAME) shows the game table and stays', () => {
    tableState = { table: lobbyTable('IN_GAME') };
    render(<Play />);
    expect(screen.getByTestId('game-table')).toBeInTheDocument();
    expect(replace).not.toHaveBeenCalled();
  });

  it('while the server state is loading it shows a loader, not a guessed screen', () => {
    tableState = { table: null };
    render(<Play />);
    expect(screen.queryByTestId('game-table')).toBeNull();
    expect(replace).not.toHaveBeenCalled();
  });
});
