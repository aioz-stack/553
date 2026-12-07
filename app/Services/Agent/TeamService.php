<?php

namespace App\Services\Agent;

use App\Enums\Currency;
use App\Enums\Role;
use App\Enums\TransactionType;
use App\Enums\WalletType;
use App\Exceptions\BusinessRuleException;
use App\Models\Agent;
use App\Models\AgentPayoutRequest;
use App\Models\AgentPlayer;
use App\Models\KeyExchange;
use App\Models\KeyExchangeShare;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Wallet\LedgerService;
use App\Services\Wallet\WalletService;
use App\Support\Points;

/**
 * Convert Commission to Wallet and Team Overview — Administrators (incl. Super Admin), Agents,
 * Master Agents only.
 *
 * Conversion moves Chips from the user's commission wallet into their own Chips wallet
 * (allocation wallet) at once: minimum 10 Chips, never more than the available commission
 * (balance less any pending withdrawal requests), serialised on the user row and keyed by
 * the request id, so a double click or a retried request converts once.
 *
 * Team Overview totals the user's whole downline (Total Player Wallets, Total Agent Wallets):
 *  - Super Admin: every agent and player on the platform;
 *  - Administrator, Incorporator, Master Agent: everyone below them at every level, through
 *    both trees — the permanent sponsor tree (users.sponsor_id) and the agent structure (sub-agents
 *    through agents.parent_agent_id and the players linked to any agent in the downline).
 * Each account is counted once; the user themself is never counted.
 */
class TeamService
{
    /** Minimum conversion, in Chips. */
    public const MIN_CONVERSION = 10;

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly WalletService $wallets,
    ) {}

    public static function allowed(User $user): bool
    {
        return $user->isSuperAdmin() || $user->isAdministrator() || $user->isAgent();
    }

    /**
     * @return array{balance: string, available: string, pending: string, converted: string, min_conversion: int}
     */
    public function commission(User $user): array
    {
        $this->authorize($user);
        $balance = (int) $this->wallets->for($user, Currency::CH, WalletType::Commission)->balance;
        $pending = $this->pendingRequests($user);
        $commissionWallet = $this->wallets->for($user, Currency::CH, WalletType::Commission);

        return [
            'balance' => Points::decimal($balance),
            'available' => Points::decimal(max(0, $balance - $pending)),
            'pending' => Points::decimal($pending),
            'converted' => Points::decimal((int) WalletTransaction::query()
                ->where('source_wallet_id', $commissionWallet->id)
                ->whereIn('type', [TransactionType::CommissionConversion->value, TransactionType::CommissionWithdrawal->value])
                ->sum('amount')),
            'min_conversion' => self::MIN_CONVERSION,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(User $user): array
    {
        $this->authorize($user);
        [$agentIds, $playerIds] = $this->downline($user);

        $sum = fn (array $ids, WalletType $type) => $ids === [] ? 0 : (int) Wallet::query()
            ->whereIn('user_id', $ids)->where('currency', Currency::CH->value)->where('type', $type->value)->sum('balance');

        // Total Revenue: Chips paid in completed Shop exchanges (Chips → Keys) by the players in this
        // scope (every player for a Super Admin). My share: what those exchanges paid this user.
        $revenue = $playerIds === [] ? 0 : (int) KeyExchange::query()
            ->whereIn('user_id', $playerIds)->where('direction', KeyExchange::CHIPS_TO_KEYS)->where('status', KeyExchange::COMPLETED)->sum('chips_amount');
        $myShare = (int) KeyExchangeShare::query()->where('recipient_user_id', $user->id)
            ->whereHas('exchange', fn ($q) => $q->where('status', KeyExchange::COMPLETED))->sum('amount');

        return [
            'total_revenue' => Points::decimal($revenue),
            'my_revenue_share' => Points::decimal($myShare),
            'total_player_wallets' => Points::decimal($sum($playerIds, WalletType::Player)),
            'total_agent_wallets' => Points::decimal($sum($agentIds, WalletType::Allocation)),
            'players' => count($playerIds),
            'agents' => count($agentIds),
            'scope' => $user->isSuperAdmin() ? 'platform' : 'downline',
        ];
    }

    /**
     * May this agent load / withdraw Chips for $account? Only an active agent, and only for an
     * agent or player in its own downline (Incorporator: its Master Agents and every player below
     * it; Master Agent: its players). Never itself, its upline or another branch.
     */
    public function canMoveChips(User $agentUser, User $account): bool
    {
        if (! $agentUser->isAgent() || ! $agentUser->isActive() || $agentUser->agent === null || $account->id === $agentUser->id) {
            return false;
        }

        if (! $account->isAgent() && ! $account->isPlayer()) {
            return false;
        }

        [$agents, $players] = $this->downline($agentUser);

        return in_array($account->id, $account->isAgent() ? $agents : $players, true);
    }

    /**
     * The user's downline, split into agent and player user ids (the user excluded).
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    public function downline(User $user): array
    {
        if ($user->isSuperAdmin()) {
            return [
                User::query()->where('role', Role::Agent->value)->pluck('id')->all(),
                User::query()->where('role', Role::Player->value)->pluck('id')->all(),
            ];
        }

        // Walk both trees until nothing new turns up: sponsored accounts, sub-agents of any agent
        // reached so far, and players linked to those agents. Keys de-duplicate every account.
        $seen = [$user->id => true];
        $agentSeen = [];
        $users = [$user->id];
        $agents = $user->isAgent() && $user->agent ? [$user->agent->id] : [];

        while ($users !== [] || $agents !== []) {
            $agentSeen += array_fill_keys($agents, true);
            $found = $users === [] ? [] : User::query()->whereIn('sponsor_id', $users)->pluck('id')->all();
            if ($agents !== []) {
                $found = array_merge(
                    $found,
                    Agent::query()->whereIn('parent_agent_id', $agents)->pluck('user_id')->all(),
                    AgentPlayer::query()->whereIn('agent_id', $agents)->pluck('player_id')->all(),
                );
            }

            $users = [];
            foreach ($found as $id) {
                if (! isset($seen[$id])) {
                    $seen[$id] = true;
                    $users[] = (int) $id;
                }
            }
            $agents = $users === [] ? [] : array_values(array_diff(Agent::query()->whereIn('user_id', $users)->pluck('id')->all(), array_keys($agentSeen)));
        }

        $ids = array_keys($seen);
        $ids = array_values(array_unique(array_diff($ids, [$user->id])));
        $roles = User::query()->whereIn('id', $ids)->pluck('role', 'id');

        $agents = [];
        $players = [];
        foreach ($roles as $id => $role) {
            $value = $role instanceof Role ? $role : Role::from($role);
            if ($value === Role::Agent) {
                $agents[] = (int) $id;
            } elseif ($value === Role::Player) {
                $players[] = (int) $id;
            }
        }

        return [$agents, $players];
    }

    private function pendingRequests(User $user): int
    {
        return $user->agent ? (int) AgentPayoutRequest::query()->where('agent_id', $user->agent->id)->where('status', 'pending')->sum('amount') : 0;
    }

    private function authorize(User $user): void
    {
        if (! self::allowed($user)) {
            throw new BusinessRuleException('Only administrators and agents can use this feature.', 403, 'forbidden');
        }
    }
}
