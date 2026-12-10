<?php

namespace App\Models;

use App\Services\Avatars\LocalAvatarGenerator;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasRoles;
    use HasTeams;
    use Notifiable;
    use TwoFactorAuthenticatable;

    /**
     * The built-in "taking work" sentinel slug. Every other
     * allowed value comes from the AvailabilityReason table,
     * which super-admins manage under Platform → Availability
     * Reasons. Only `available` is hard-coded because it's the
     * implicit default state for operators who don't need a
     * specific reason to be working.
     */
    public const AVAILABILITY_AVAILABLE = 'available';

    protected $fillable = [
        'name',
        'email',
        'password',
        'timezone',
        'locale',
        'availability_status',
        'availability_changed_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * Override Jetstream's `defaultProfilePhotoUrl()` fallback so we
     * never hit ui-avatars.com. When the user has no uploaded photo,
     * generate a self-contained SVG data URL from the user's name
     * via LocalAvatarGenerator instead. Fully offline, no external
     * HTTP, deterministic color per name.
     *
     * HasProfilePhoto's own `profile_photo_url` accessor calls this
     * method when `profile_photo_path` is null, so overriding here
     * automatically fixes every place Jetstream renders an avatar
     * (client switcher, portal, Filament user menu's Jetstream
     * fallback path).
     */
    /**
     * The otpauth:// URL behind the 2FA QR code.
     *
     * Fortify labels the entry with `app.name`; we label it with the
     * site's hostname (e.g. orbital.example.com) so someone with
     * several Orbital sites — or several accounts — can tell the codes
     * apart in their authenticator app.
     */
    public function twoFactorQrCodeUrl()
    {
        return app(TwoFactorAuthenticationProvider::class)->qrCodeUrl(
            self::twoFactorIssuer(),
            $this->{Fortify::username()},
            Fortify::currentEncrypter()->decrypt($this->two_factor_secret)
        );
    }

    public static function twoFactorIssuer(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : (string) config('app.name');
    }

    protected function defaultProfilePhotoUrl(): string
    {
        return app(LocalAvatarGenerator::class)
            ->dataUrlFor($this->name ?? '?');
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'availability_changed_at' => 'datetime',
            // When this user's two-factor grace window started. Stamped
            // on first request under the policy, NOT derived from
            // created_at — see App\Services\Auth\TwoFactorPolicy.
            'two_factor_grace_started_at' => 'datetime',
        ];
    }

    /**
     * True when this user should receive new work on any channel.
     * Convenience wrapper — returns true when at least one channel
     * is unblocked. Used by the availability selector UI to decide
     * the badge color (green vs gray).
     */
    public function isAvailableForWork(): bool
    {
        return $this->isAvailableForVoice() || $this->isAvailableForNonVoice();
    }

    /**
     * True when this user should receive voice work (phone calls).
     * Read by QueueMemberSyncer to pause/unpause Asterisk queue
     * membership.
     */
    public function isAvailableForVoice(): bool
    {
        return ! $this->currentReasonBlocks('blocks_voice');
    }

    /**
     * True when this user should receive non-voice work (email,
     * SMS, chat). Read by the operator email inbox to show/hide
     * unclaimed threads.
     */
    public function isAvailableForNonVoice(): bool
    {
        return ! $this->currentReasonBlocks('blocks_non_voice');
    }

    /**
     * Check if the operator's current availability reason blocks
     * the given channel. Returns false (not blocked) for null,
     * empty, or unknown statuses as a safety net.
     */
    private function currentReasonBlocks(string $field): bool
    {
        if (empty($this->availability_status) || $this->availability_status === self::AVAILABILITY_AVAILABLE) {
            return false;
        }

        $reason = AvailabilityReason::query()
            ->where('slug', $this->availability_status)
            ->first();

        if (! $reason) {
            return false;
        }

        return (bool) $reason->{$field};
    }

    /**
     * Preferred timezone for rendering dates to this user. Falls
     * back to the platform default when the user hasn't picked
     * one on their profile page. Pass the return value to
     * Filament table/column `->timezone()` modifiers or Carbon's
     * `->setTimezone()` at display time — database writes keep
     * using UTC via `config('app.timezone')`.
     */
    public function displayTimezone(): string
    {
        return ! empty($this->timezone)
            ? $this->timezone
            : (string) config('app.timezone');
    }

    /**
     * Preferred UI language for this user, falling back to the
     * platform default when unset. The `ApplyUserPreferences`
     * middleware calls `app()->setLocale()` with this value on
     * every authenticated request.
     */
    public function displayLocale(): string
    {
        return ! empty($this->locale)
            ? $this->locale
            : (string) config('app.locale');
    }

    /**
     * Check if this user holds the team-less super_admin role.
     *
     * Temporarily clears the team context so Spatie evaluates the role
     * at the platform (null team) level regardless of currentTeam.
     */
    public function isSuperAdmin(): bool
    {
        $registrar = app(PermissionRegistrar::class);
        $originalTeamId = $registrar->getPermissionsTeamId();

        $registrar->setPermissionsTeamId(null);
        try {
            return $this->hasRole('super_admin');
        } finally {
            $registrar->setPermissionsTeamId($originalTeamId);
        }
    }

    public const ROLE_SUPER_ADMIN = 'super_admin';

    public const ROLE_MANAGER = 'manager';

    /**
     * Check if this user holds the team-less manager role.
     */
    public function isManager(): bool
    {
        return $this->hasPlatformRole(self::ROLE_MANAGER);
    }

    /**
     * Can this user run the business side of the platform — clients,
     * staff, orchestrations, AI agents, call history — across every
     * client? True for super admins and managers.
     *
     * The technical side (trunks, SIP proxy, failover, Platform and
     * Telephony Settings, TLS, system tools, roles) stays behind
     * isSuperAdmin().
     */
    public function canManagePlatform(): bool
    {
        return $this->hasPlatformRole(self::ROLE_SUPER_ADMIN, self::ROLE_MANAGER);
    }

    /**
     * May this user edit, delete or reset the account of $target?
     * Super admins can manage anyone; managers can manage staff and
     * client users below them, but never another manager or a super
     * admin — so a manager can't take over or lock out a higher account.
     */
    public function canManageUser(self $target): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if (! $this->isManager()) {
            return false;
        }

        return ! $target->hasPlatformRole(self::ROLE_SUPER_ADMIN, self::ROLE_MANAGER);
    }

    /**
     * Platform role names this user may hand out. Managers can't create
     * managers or super admins.
     *
     * @param  array<int, string>  $roleNames
     * @return array<int, string>
     */
    public function assignablePlatformRoles(array $roleNames): array
    {
        if ($this->isSuperAdmin()) {
            return array_values($roleNames);
        }

        return array_values(array_diff($roleNames, [self::ROLE_SUPER_ADMIN, self::ROLE_MANAGER]));
    }

    /**
     * Does the user hold any of these team-less (platform) roles?
     */
    public function hasPlatformRole(string ...$names): bool
    {
        $registrar = app(PermissionRegistrar::class);
        $originalTeamId = $registrar->getPermissionsTeamId();

        $registrar->setPermissionsTeamId(null);
        try {
            return $this->hasAnyRole($names);
        } finally {
            $registrar->setPermissionsTeamId($originalTeamId);
        }
    }

    /**
     * Does this user hold any team-less platform role?
     *
     * Used to gate access to the operator workspace. Role names are
     * platform-operator-defined, so we check by team_id rather than
     * by hardcoded role names.
     */
    public function hasAnyPlatformRole(): bool
    {
        $registrar = app(PermissionRegistrar::class);
        $originalTeamId = $registrar->getPermissionsTeamId();

        $registrar->setPermissionsTeamId(null);
        try {
            $this->unsetRelation('roles');

            return $this->roles->isNotEmpty();
        } finally {
            $registrar->setPermissionsTeamId($originalTeamId);
        }
    }

    /**
     * Does this user belong to at least one real client team?
     *
     * "Real client" = a Team row with `personal_team = false`. The
     * super-admin's "Platform" team is `personal_team = true` and
     * doesn't count, so a super-admin only passes this check when
     * they've been explicitly attached to a customer client — i.e.
     * when the platform operator is dog-fooding their own product.
     */
    public function belongsToAnyTenant(): bool
    {
        return $this->teams()
            ->where('personal_team', false)
            ->exists();
    }

    /**
     * Gate access to every Filament panel on the platform.
     *
     *   admin    — super_admin and manager (technical pages inside it
     *              check isSuperAdmin() themselves)
     *   operator — any team-less platform role (super_admin, operator,
     *              supervisor, or whatever else is defined)
     *   portal   — users who belong to at least one real client team.
     *              Super-admin is NOT auto-admitted — they only see the
     *              portal if they've been explicitly added to a client
     *              (dog-fooding scenario).
     *
     * When a user hits the wrong panel, Filament's Authenticate middleware
     * falls back to `aborts` / 403. PanelRedirect runs earlier in the
     * middleware chain and turns those denials into a friendly redirect
     * to the user's actual home panel.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return match ($panel->getId()) {
            'admin' => $this->canManagePlatform(),
            'operator' => $this->hasAnyPlatformRole(),
            'portal' => $this->belongsToAnyTenant(),
            default => false,
        };
    }

    public function extensions(): MorphMany
    {
        return $this->morphMany(Extension::class, 'assignable');
    }

    /**
     * Agent group memberships — polymorphic. A staff user can belong to
     * one or more platform agent groups (queues ring those groups).
     */
    public function agentGroupMemberships(): MorphMany
    {
        return $this->morphMany(AgentGroupMember::class, 'member');
    }

    /**
     * IDs of email queues this operator can work, based on their
     * AgentGroup memberships. Used by the inbox query to scope
     * which unclaimed threads are visible.
     *
     * @return array<int, int>
     */
    public function emailQueueIds(): array
    {
        $groupIds = $this->agentGroupMemberships()
            ->pluck('agent_group_id')
            ->all();

        if (empty($groupIds)) {
            return [];
        }

        return EmailQueue::query()
            ->whereIn('agent_group_id', $groupIds)
            ->where('is_active', true)
            ->pluck('id')
            ->all();
    }

    /**
     * IDs of message queues (SMS/MMS and the other text transports)
     * this operator can work, from the same AgentGroup memberships.
     * Same shape and same purpose as emailQueueIds() — an operator's
     * group decides what they see, whatever the channel.
     *
     * @return array<int, int>
     */
    public function messageQueueIds(): array
    {
        $groupIds = $this->agentGroupMemberships()
            ->pluck('agent_group_id')
            ->all();

        if (empty($groupIds)) {
            return [];
        }

        return MessageQueue::query()
            ->whereIn('agent_group_id', $groupIds)
            ->where('is_active', true)
            ->pluck('id')
            ->all();
    }

    /**
     * Operator skills — used by the QueueMemberSyncer to compute
     * which queues this operator can answer for in the shared
     * pool. Pivot carries `level` (1–5) and an optional `notes`
     * field for operator-side context like certification dates.
     */
    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(Skill::class, 'skill_user')
            ->withPivot(['level', 'notes'])
            ->withTimestamps();
    }
}
