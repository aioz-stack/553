<?php

namespace App\Models;

use App\Enums\Ability;
use App\Enums\Currency;
use App\Enums\LoaderPermission;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Enums\WalletType;
use App\Support\Avatars;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Role, status and created_by are intentionally not mass assignable from
     * request data; services set them explicitly.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'phone',
        'profile_picture',
        'password',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'status' => UserStatus::class,
            'preferences' => 'array',
            'approved_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'archived_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    /** Motion quality levels for the game's animations (Settings → Motion Effects). */
    public const MOTION_LEVELS = ['low', 'medium', 'high'];

    /** Default game settings for a player who has never changed them. */
    public const DEFAULT_PREFERENCES = ['bgm' => true, 'sfx' => true, 'motion' => 'high'];

    /** The cartoon avatar to show for this player (always a valid id; see App\Support\Avatars). */
    public function avatarId(): string
    {
        return Avatars::for($this->avatar, (int) $this->id);
    }

    /**
     * This player's game settings (BGM, sound effects, motion quality), defaults filled in.
     * motion_chosen: the player picked a Motion Effects level themselves. Until then the app picks
     * one for the device (Medium on weak phones, else High) instead of applying the default High.
     * A saved Medium / Low from before this flag counts as chosen (High can't be told from the default).
     *
     * @return array{bgm: bool, sfx: bool, motion: string, motion_chosen: bool}
     */
    public function gamePreferences(): array
    {
        $saved = is_array($this->preferences) ? $this->preferences : [];
        $p = array_merge(self::DEFAULT_PREFERENCES, array_intersect_key($saved, self::DEFAULT_PREFERENCES));

        return [
            'bgm' => (bool) $p['bgm'],
            'sfx' => (bool) $p['sfx'],
            'motion' => in_array($p['motion'], self::MOTION_LEVELS, true) ? $p['motion'] : 'high',
            'motion_chosen' => (bool) ($saved['motion_chosen'] ?? (isset($saved['motion']) && in_array($saved['motion'], ['low', 'medium'], true))),
        ];
    }

    public function profile(): HasOne
    {
        return $this->hasOne(PlayerProfile::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class)->withTimestamps();
    }

    public function administratorLimits(): HasMany
    {
        return $this->hasMany(AdministratorLimit::class);
    }

    public function wallets(): HasMany
    {
        return $this->hasMany(Wallet::class);
    }

    public function agent(): HasOne
    {
        return $this->hasOne(Agent::class);
    }

    /**
     * The agent that owns this player (through agent_players).
     */
    public function owningAgent(): HasOneThrough
    {
        return $this->hasOneThrough(Agent::class, AgentPlayer::class, 'player_id', 'id', 'id', 'agent_id');
    }

    public function agentLink(): HasOne
    {
        return $this->hasOne(AgentPlayer::class, 'player_id');
    }

    public function seats(): HasMany
    {
        return $this->hasMany(GamePlayer::class);
    }

    public function gameResults(): HasMany
    {
        return $this->hasMany(GameResult::class);
    }

    /** The account that referred this one (permanent; null = no referral). */
    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'sponsor_id');
    }

    /** Who approved this registration (the link owner, or a Super Admin). */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(self::class, 'approved_by');
    }

    /** Who rejected this registration. */
    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rejected_by');
    }

    /**
     * Hierarchy rank written to users.access_level, top to bottom. Display only: it grants nothing.
     */
    public const ACCESS_LEVELS = [
        'super_admin' => '1 - Super Admin',
        'admin' => '2 - Administrator',
        'loader' => '3 - Loader',
        'agent' => '4 - Incorporator',
        'master' => '5 - Master Agent',
        'player' => '6 - Player',
    ];

    protected static function booted(): void
    {
        // Agents get their Incorporator / Master level once their agents row exists (see Agent::booted).
        static::saving(function (User $user) {
            if ($user->role !== null && ($user->isDirty('role') || $user->access_level === null)) {
                $user->access_level = $user->accessLevel();
            }
        });
    }

    /** "1 - Super Admin" … "6 - Player". Reads the agent level without caching the agent relation. */
    public function accessLevel(): string
    {
        $key = match (true) {
            $this->isSuperAdmin() => 'super_admin',
            $this->isAdministrator() => 'admin',
            $this->isLoader() => 'loader',
            $this->isAgent() => ($this->relationLoaded('agent')
                ? $this->agent?->level?->value
                : ($this->exists ? Agent::query()->where('user_id', $this->id)->first()?->level?->value : null)) ?? 'agent',
            default => 'player',
        };

        return self::ACCESS_LEVELS[$key] ?? self::ACCESS_LEVELS['player'];
    }

    /** Re-derives users.access_level (after a role or agent-level change) without touching updated_at. */
    public function syncAccessLevel(): void
    {
        $level = $this->accessLevel();
        if ($this->access_level !== $level) {
            $this->timestamps = false;
            $this->forceFill(['access_level' => $level])->saveQuietly();
            $this->timestamps = true;
        }
    }

    /**
     * The account type shown in the Admin Panel: admin, agent (Incorporator), master or player.
     */
    public function accountType(): string
    {
        if ($this->isPlayer()) {
            return 'player';
        }

        if ($this->isAgent()) {
            return $this->agent?->level?->value ?? 'agent';
        }

        return $this->isLoader() ? 'loader' : 'admin';
    }

    public function accountTypeLabel(): string
    {
        return match ($this->accountType()) {
            'player' => 'Player',
            'agent' => 'Incorporator',
            'master' => 'Master Agent',
            default => $this->role->label(),
        };
    }

    public function scopeRole(Builder $query, Role $role): Builder
    {
        return $query->where('role', $role->value);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === Role::SuperAdmin;
    }

    /** Players are shut out while player sign-in is switched off (config pusoy.features.player_login). */
    public function signInBlocked(): bool
    {
        return $this->isPlayer() && ! config('pusoy.features.player_login');
    }

    public const SIGN_IN_DISABLED_MESSAGE = 'Player sign-in is temporarily disabled. Please try again later.';

    public function isLoader(): bool
    {
        return $this->role === Role::Loader;
    }

    /** A Loader Account's own permission (never granted to anyone else). */
    public function hasLoaderPermission(LoaderPermission $permission): bool
    {
        if (! $this->isLoader() || ! $this->isActive()) {
            return false;
        }

        return $this->relationLoaded('permissions')
            ? $this->permissions->contains('key', $permission->value)
            : $this->permissions()->where('key', $permission->value)->exists();
    }

    /**
     * The Admin whose Chips a Loader Account loads (the Admin who created it). Null when that
     * Admin is gone or no longer active — then the Loader cannot load.
     */
    public function employer(): ?User
    {
        $employer = $this->created_by ? User::query()->find($this->created_by) : null;

        return $employer && $employer->isActive() && ($employer->isSuperAdmin() || $employer->isAdministrator()) ? $employer : null;
    }

    public function isAdministrator(): bool
    {
        return $this->role === Role::Administrator;
    }

    public function isAgent(): bool
    {
        return $this->role === Role::Agent;
    }

    public function isPlayer(): bool
    {
        return $this->role === Role::Player;
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /**
     * Super Admins hold every ability; administrators hold only those granted.
     */
    public function hasAbility(Ability $ability): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if (! $this->isAdministrator()) {
            return false;
        }

        return $this->relationLoaded('permissions')
            ? $this->permissions->contains('key', $ability->value)
            : $this->permissions()->where('key', $ability->value)->exists();
    }

    /**
     * @return list<string>
     */
    public function abilityKeys(): array
    {
        if ($this->isSuperAdmin()) {
            return array_map(fn (Ability $a) => $a->value, Ability::cases());
        }

        if (! $this->isAdministrator() && ! $this->isLoader()) {
            return [];
        }

        return $this->permissions()->pluck('key')->all();
    }

    /**
     * Notifications broadcast on the same private channel as game events.
     */
    public function receivesBroadcastNotificationsOn(): string
    {
        return 'user.'.$this->id;
    }

    public function wallet(Currency $currency, WalletType $type = WalletType::Player): ?Wallet
    {
        return $this->wallets()->where('currency', $currency->value)->where('type', $type->value)->first();
    }
}
