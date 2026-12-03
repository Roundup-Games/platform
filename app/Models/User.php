<?php

namespace App\Models;

use App\Dto\HomeArea;
use App\Enums\ContentLanguage;
use App\Enums\HomeAreaPrecision;
use App\Enums\LocalSubscriptionSource;
use App\Enums\OAuthProvider;
use App\Enums\RelationshipType;
use App\Models\Concerns\HasEntitySeo;
use App\Models\Concerns\HasPlatformUuid;
use App\Notifications\Channels\DiscordChannel;
use App\Services\ProfileVisibilityResolver;
use App\Services\ScopedRoleService;
use App\Services\SlugService;
use App\Services\SocialGraphService;
use App\Services\UserPreferenceResolver;
use App\Traits\StringMorphMediaKey;
use Database\Factories\UserFactory;
use Escalated\Laravel\Concerns\PresentsAsTicketSubject;
use Escalated\Laravel\Contracts\HasTickets;
use Escalated\Laravel\Contracts\Ticketable;
use Escalated\Laravel\Contracts\TicketSubject;
use Escalated\Laravel\Models\Ticket;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Paddle\Billable;
use Laravel\Sanctum\HasApiTokens;
use RalphJSmit\Laravel\SEO\SchemaCollection;
use RalphJSmit\Laravel\SEO\Support\HasSEO;
use RalphJSmit\Laravel\SEO\Support\SEOData;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Traits\HasRoles;
use Spatie\SchemaOrg\Person as SchemaPerson;
use Spatie\Translatable\HasTranslations;

/**
 * @property-read Game[] $ownedGames
 * @property-read Location|null $linkedLocation
 * @property-read City|null $homeCity
 * @property-read GoogleCalendarConnection|null $googleCalendarConnection
 * @property-read GMProfile|null $gmProfile
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $password_set_at
 * @property Carbon|null $disabled_at
 * @property string|null $slug
 * @property ContentLanguage|null $preferred_language
 * @property string|null $timezone
 * @property bool $timezone_manually_set
 * @property string|null $avatar_url
 * @property Collection<int, UserVibePreference>|null $vibePreferences
 * @property Carbon|null $privacy_policy_accepted_at
 * @property Carbon|null $terms_accepted_at
 * @property array<string, mixed>|null $reliability_score
 * @property array<string, mixed>|null $notification_settings
 * @property array<string, string>|null $privacy_settings
 * @property string|null $home_city_id
 * @property HomeAreaPrecision|null $home_precision
 * @property string|null $home_latitude
 * @property string|null $home_longitude
 * @property string|null $home_geohash_4
 * @property string|null $home_geohash_5
 * @property string|null $home_district
 * @property string|null $home_source
 * @property Carbon|null $home_set_at
 */
#[Fillable([
    'name',
    'email',
    'password',
    'email_verified_at',
    'avatar_url',
    'profile_complete',
    'gender',
    'gender_consent',
    'pronouns',
    'phone',
    'privacy_settings',
    'notification_settings',
    'weekly_digest_enabled',
    'reliability_score',
    'reliability_computed_at',
    'profile_version',
    'profile_updated_at',
    'privacy_policy_accepted_at',
    'terms_accepted_at',
    'password_set_at',
    'is_disabled',
    'disabled_at',
    'can_create_public_entries',
    'max_links_per_entity',
    'preferred_language',
    'timezone',
    'timezone_manually_set',
    'location',
    'location_id',
    // A member's home area (D351): written only by HomeAreaService — listed
    // fillable because the service fills them in one go, not because a
    // request may write them.
    'home_city_id',
    'home_precision',
    'home_latitude',
    'home_longitude',
    'home_geohash_4',
    'home_geohash_5',
    'home_district',
    'home_source',
    'home_set_at',
    'bio',
    'slug',
    // Signup attribution — write-once at signup, never overwritten on login.
    // See 2026_07_18_150000_add_signup_attribution_to_users_table.php.
    'signup_oauth_provider',
    'first_touch_referer_domain',
    'first_touch_path',
    'signup_content_type',
    'signup_content_slug',
    // Per-locale curated SEO overrides (D172) — the admin form's SeoFields
    // section writes these translatable jsonb columns (Team mirrors this).
    'seo_title',
    'seo_description',
])]
#[Hidden(['password', 'remember_token', 'paddle_id', 'gender', 'gender_consent', 'analytics_consent'])]
class User extends Authenticatable implements FilamentUser, HasLocalePreference, HasMedia, MustVerifyEmail, Ticketable, TicketSubject
{
    use Billable;
    use HasApiTokens;
    use HasEntitySeo;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasPlatformUuid;
    use HasRoles;
    use HasSEO;
    use HasTickets;
    use HasTranslations;
    use InteractsWithMedia;
    use Notifiable;
    use PresentsAsTicketSubject;
    use StringMorphMediaKey { StringMorphMediaKey::media insteadof InteractsWithMedia; }

    protected $keyType = 'string';

    public $incrementing = false;

    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if ($user->slug === null || $user->slug === '') {
                $user->slug = static::generateUniqueSlug($user->name);
            }
        });

        // Enforce the write-once contract on the six signup-attribution
        // columns (M056/S02 + S03): these are set ONCE at User::create in
        // the two signup paths (OAuthController::callback,
        // RegisteredUserController::store) and must NEVER be overwritten on
        // a subsequent update() — they are the system-of-record for the
        // Signup Attribution Report and the S04 community-link funnel.
        //
        // Defensively: on update, restore the original value for any
        // dirty write-once key whose original is non-null, and log a
        // structured warning so the leak is observable. A null original
        // (legacy users pre-M056, or a signup path that legitimately
        // omits the field) is left writable so backfill scripts can run
        // via the normal Eloquent path. Escape hatch for one-off repairs:
        // raw DB queries (DB::table('users')->where(...)->update([...])).
        static::updating(function (User $user): void {
            $dirty = $user->getDirty();
            foreach (self::WRITE_ONCE_ATTRIBUTION_COLUMNS as $column) {
                if (! array_key_exists($column, $dirty)) {
                    continue;
                }

                $original = $user->getOriginal($column);
                if ($original === null) {
                    continue;
                }

                $attempted = $dirty[$column];
                Log::warning('user.write_once_attribution_violation', [
                    // Project-canonical pattern for stringifying a model key
                    // under PHPStan L9 (see CommunityLinkFunnelService::cacheKey).
                    'user_id' => is_int($k = $user->getKey()) || is_string($k) ? (string) $k : '',
                    'column' => $column,
                    // Coerce non-scalar attempted values to a safe log shape
                    // (these columns are scalars in practice, but getDirty()
                    // types as mixed under PHPStan). json_encode keeps the
                    // value observable without the (string) cast tripping
                    // PHPStan's strict scalar-rules.
                    'attempted_value' => is_scalar($attempted) || $attempted === null
                        ? $attempted
                        : json_encode($attempted),
                ]);

                // Restore the original persisted value via setAttribute().
                // None of these six columns carry a cast (they are plain
                // string / bigint columns), so setAttribute is type-
                // preserving. setRawAttribute does not exist; setAttribute is
                // the public Eloquent API for this.
                $user->setAttribute($column, $original);
            }
        });
    }

    /**
     * Columns that record signup acquisition provenance and must never be
     * overwritten after the initial User::create. See the docblocks on the
     // matching migrations for the data contract.
     */
    private const WRITE_ONCE_ATTRIBUTION_COLUMNS = [
        'signup_oauth_provider',
        'first_touch_referer_domain',
        'first_touch_path',
        'signup_content_type',
        'signup_content_slug',
    ];

    /** @var array<int, string> */
    public array $translatable = ['seo_title', 'seo_description'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'profile_complete' => 'boolean',
            'privacy_settings' => 'array',
            'notification_settings' => 'array',
            'profile_version' => 'integer',
            'profile_updated_at' => 'datetime',
            'password_set_at' => 'datetime',
            'privacy_policy_accepted_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'is_disabled' => 'boolean',
            'disabled_at' => 'datetime',
            'can_create_public_entries' => 'boolean',
            'timezone_manually_set' => 'boolean',
            'preferred_language' => ContentLanguage::class,
            'reliability_score' => 'array',
            'reliability_computed_at' => 'datetime',
            'max_links_per_entity' => 'integer',
            'anonymized_at' => 'datetime',
            'gender_consent' => 'boolean',
            'analytics_consent' => 'boolean',
            'last_login_at' => 'datetime',
            'home_set_at' => 'datetime',
            'home_latitude' => 'decimal:7',
            'home_longitude' => 'decimal:7',
            'home_precision' => HomeAreaPrecision::class,
        ];
    }

    // ── Avatar ─────────────────────────────────────────

    /**
     * Resolve avatar URL: media library upload first, then fallback to DB column (OAuth).
     *
     * @return Attribute<string, string>
     */
    protected function avatarUrl(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value) {
                $media = $this->getFirstMedia('avatar');
                if ($media !== null) {
                    // thumb conversion (32–48px component renders) — serving
                    // the original 2–5MB upload for a tiny avatar wastes
                    // bandwidth on every list page. SEO paths already use
                    // getUrl('thumb'); image-fallback.js covers any media
                    // whose thumb conversion has not been generated yet.
                    return $media->getUrl('thumb');
                }

                return $value;
            },
        );
    }

    // ── Relationships ──────────────────────────────────

    /**
     * @return HasMany<LinkedAccount, $this>
     */
    public function linkedAccounts()
    {
        return $this->hasMany(LinkedAccount::class);
    }

    /**
     * The user's linked Discord account, if any.
     *
     * Used by {@see DiscordChannel} to resolve
     * the recipient snowflake (provider_user_id) for DM delivery (D118).
     * Returns null when the user has not linked a Discord account — the
     * channel treats that as a graceful no-op.
     */
    public function discordLinkedAccount(): ?LinkedAccount
    {
        return $this->linkedAccounts()
            ->where('provider', OAuthProvider::Discord)
            ->first();
    }

    /**
     * @return HasMany<McpClient, $this>
     */
    public function mcpClients()
    {
        return $this->hasMany(McpClient::class);
    }

    /**
     * The user's Google Calendar managed-sync connection (M083/S02, D287).
     *
     * ONE row per user (unique on google_calendar_connections.user_id) —
     * reconnect replaces the row. Null when the user has never connected:
     * every calendar-sync surface treats that as a plain no-op, and the
     * CalendarSyncGate refuses connect attempts before one exists.
     *
     * @return HasOne<GoogleCalendarConnection, $this>
     */
    public function googleCalendarConnection(): HasOne
    {
        return $this->hasOne(GoogleCalendarConnection::class);
    }

    /**
     * @return HasMany<ActivityLog, $this>
     */
    public function activityLogs()
    {
        return $this->hasMany(ActivityLog::class);
    }

    /**
     * Tickets opened by this user (polymorphic requester).
     *
     * Overrides {@see HasTickets::escalatedTickets()}
     * with an explicit generic return type so static analysis infers Ticket
     * from create()/make() calls on the relation.
     *
     * @return MorphMany<Ticket, $this>
     */
    public function escalatedTickets(): MorphMany
    {
        return $this->morphMany(Ticket::class, 'requester');
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function linkedLocation()
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    /**
     * The hub a member's home area belongs to (D351). The column is written
     * only by HomeAreaService, and becomes null when the hub row is deleted:
     * a member is never deleted with a hub.
     *
     * @return BelongsTo<City, $this>
     */
    public function homeCity(): BelongsTo
    {
        return $this->belongsTo(City::class, 'home_city_id');
    }

    /**
     * The member's home area as the row holds it (D351, D352), or null when
     * they have none: no hub, no precision, or a hub that no longer exists.
     * Nothing is derived here.
     *
     * Needs the homeCity relation: eager-load it (`with('homeCity')`) when
     * calling this for a list, as strict mode refuses a lazy load there.
     */
    public function homeArea(): ?HomeArea
    {
        if ($this->home_city_id === null || $this->home_precision === null) {
            return null;
        }

        $city = $this->homeCity;

        if ($city === null) {
            return null;
        }

        return new HomeArea(
            city: $city,
            precision: $this->home_precision,
            latitude: $this->home_latitude === null ? null : (float) $this->home_latitude,
            longitude: $this->home_longitude === null ? null : (float) $this->home_longitude,
            geohash4: $this->home_geohash_4,
            geohash5: $this->home_geohash_5,
            district: $this->home_district,
            source: $this->home_source,
        );
    }

    /**
     * Whether the member has a home area — answered from the row alone,
     * without loading the hub.
     */
    public function hasHomeArea(): bool
    {
        return $this->home_city_id !== null && $this->home_precision !== null;
    }

    /**
     * The 4-character tile of the member's home area — the key of every
     * tile query on members (dashboard, discovery, sweep) and of the caches
     * those queries fill.
     *
     * Read from the row: HomeAreaService derives home_geohash_4 from exactly
     * the stored coordinates, so nothing is computed here. Null when the
     * member has no home area or their hub carries no centroid yet. A member
     * whose hub was deleted keeps residual columns but no home area, so the
     * tile is only theirs while {@see hasHomeArea()} holds.
     */
    public function geohash4(): ?string
    {
        return $this->hasHomeArea() ? $this->home_geohash_4 : null;
    }

    /**
     * The member's home coordinates — the hub's centroid, or the centre of
     * their cell at neighborhood precision — or null when they have no home
     * area or their hub carries no centroid yet.
     *
     * Read from the row, without loading the hub: the origin of every
     * distance a dashboard or a discovery page computes for a member. Like
     * geohash4(), it answers null for the residual columns of a deleted hub.
     *
     * @return array{lat: float, lng: float}|null
     */
    public function homeCoordinates(): ?array
    {
        if (! $this->hasHomeArea() || $this->home_latitude === null || $this->home_longitude === null) {
            return null;
        }

        return ['lat' => (float) $this->home_latitude, 'lng' => (float) $this->home_longitude];
    }

    /**
     * Get the user's preferred locale for notifications and translations.
     *
     * Implements HasLocalePreference so Laravel's notification system
     * automatically sets the correct locale before calling toMail/toDatabase/toPush.
     */
    public function preferredLocale(): ?string
    {
        return $this->preferred_language?->value;
    }

    /**
     * @return BelongsToMany<Team, $this, TeamMember>
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'team_members')
            ->using(TeamMember::class);
    }

    /**
     * @return BelongsToMany<Team, $this, TeamMember>
     */
    public function activeTeam()
    {
        return $this->belongsToMany(Team::class, 'team_members')
            ->using(TeamMember::class)
            ->wherePivot('status', 'active')
            ->withPivot(['role', 'status', 'jersey_number', 'position', 'joined_at'])
            ->orderByPivot('joined_at', 'desc')
            ->limit(1);
    }

    /** @return HasMany<Game, $this> */
    public function ownedGames(): HasMany
    {
        return $this->hasMany(Game::class, 'owner_id');
    }

    /**
     * D119 opt-in rows where this user is the organizer (M057/S02).
     *
     * The daily digest eligibility query traverses `owner.discordGuildOrganizers`
     * to find games whose owner has a row with publish_enabled=true for a given
     * guild — the set-based form of the card publisher's per-owner opt-in gate.
     * FK is `discord_guild_organizers.user_id` → users.id (cascade-on-delete).
     *
     * @return HasMany<DiscordGuildOrganizer, $this>
     */
    public function discordGuildOrganizers(): HasMany
    {
        return $this->hasMany(DiscordGuildOrganizer::class, 'user_id');
    }

    /**
     * @return BelongsToMany<Game, $this, GameParticipant>
     */
    public function gameParticipations()
    {
        return $this->belongsToMany(Game::class, 'game_participants')
            ->using(GameParticipant::class)
            ->withPivot(['role', 'status'])
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<Game, $this, GameApplication>
     */
    public function gameApplications()
    {
        return $this->belongsToMany(Game::class, 'game_applications')
            ->using(GameApplication::class)
            ->withPivot(['status', 'message'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<Campaign, $this>
     */
    public function ownedCampaigns()
    {
        return $this->hasMany(Campaign::class, 'owner_id');
    }

    /**
     * @return BelongsToMany<Campaign, $this, CampaignParticipant>
     */
    public function campaignParticipations()
    {
        return $this->belongsToMany(Campaign::class, 'campaign_participants')
            ->using(CampaignParticipant::class)
            ->withPivot(['role', 'status'])
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<Campaign, $this, CampaignApplication>
     */
    public function campaignApplications()
    {
        return $this->belongsToMany(Campaign::class, 'campaign_applications')
            ->using(CampaignApplication::class)
            ->withPivot(['status', 'message'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<Event, $this>
     */
    public function organizedEvents()
    {
        return $this->hasMany(Event::class, 'organizer_id');
    }

    /**
     * @return HasMany<EventRegistration, $this>
     */
    public function eventRegistrations()
    {
        return $this->hasMany(EventRegistration::class);
    }

    /**
     * @return BelongsToMany<GameSystem, $this>
     */
    public function gameSystemPreferences(): BelongsToMany
    {
        return $this->belongsToMany(GameSystem::class, 'user_game_system_preferences')
            ->withPivot('preference_type');
    }

    /**
     * @return BelongsToMany<GameSystem, $this>
     */
    public function favoriteGameSystems()
    {
        return $this->belongsToMany(GameSystem::class, 'user_game_system_preferences')
            ->wherePivot('preference_type', 'favorite');
    }

    /**
     * @return BelongsToMany<GameSystem, $this>
     */
    public function avoidedGameSystems()
    {
        return $this->belongsToMany(GameSystem::class, 'user_game_system_preferences')
            ->wherePivot('preference_type', 'avoid');
    }

    /**
     * @return HasMany<UserVibePreference, $this>
     */
    public function vibePreferences()
    {
        return $this->hasMany(UserVibePreference::class);
    }

    /**
     * @return HasMany<UserVibePreference, $this>
     */
    public function favoriteVibes()
    {
        return $this->hasMany(UserVibePreference::class)
            ->where('preference_type', 'favorite');
    }

    /**
     * @return HasMany<UserVibePreference, $this>
     */
    public function avoidedVibes()
    {
        return $this->hasMany(UserVibePreference::class)
            ->where('preference_type', 'avoid');
    }

    /**
     * @return HasMany<PushSubscription, $this>
     */
    public function pushSubscriptions()
    {
        return $this->hasMany(PushSubscription::class);
    }

    // ── Preference Resolution ─────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function resolvedGameSystemPreferences(): array
    {
        return app(UserPreferenceResolver::class)->resolvedGameSystemPreferences($this);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolvedVibePreferences(): array
    {
        return app(UserPreferenceResolver::class)->resolvedVibePreferences($this);
    }

    // ── Spatie Media Library ──────────────────────────

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('avatar')
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp']);
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->width(150)
            ->height(150)
            ->sharpen(10);
    }

    // ── User Relationships ────────────────────────────

    /**
     * Discovery view tracking row (1:1 with User).
     * Used for sweep targeting: last_discovery_view filters active users,
     * geohash_4 enables skip-if-location-unchanged optimization.
     *
     * @return HasOne<GMProfile, $this>
     */
    public function gmProfile()
    {
        return $this->hasOne(GMProfile::class);
    }

    /**
     * @return HasMany<GmSocialLink, $this>
     */
    public function gmSocialLinks()
    {
        return $this->hasMany(GmSocialLink::class)->orderBy('platform');
    }

    /**
     * @return HasMany<LocalSubscription, $this>
     */
    public function localSubscriptions()
    {
        return $this->hasMany(LocalSubscription::class);
    }

    /**
     * The user's active comp membership row, if any — the admin
     * withdraw gate reads this; eager-loadable so per-row visibility
     * checks stay query-free.
     *
     * @return HasOne<LocalSubscription, $this>
     */
    public function activeComp(): HasOne
    {
        return $this->hasOne(LocalSubscription::class)
            ->where('source', LocalSubscriptionSource::Comp->value)
            ->active();
    }

    /**
     * The user's held badges — one lifecycle-stamped row per badge
     * (badge_user, D186 spec §2.2). Revoked and lapsed rows stay
     * present (spec principle 4: lapse honestly, never vanish).
     *
     * @return HasMany<BadgeUser, $this>
     */
    public function badges(): HasMany
    {
        return $this->hasMany(BadgeUser::class);
    }

    /**
     * The user's badge audit trail through their badge_user holds —
     * every BadgeEvent for this user across all badges (spec §2.3),
     * joined on badge_events.badge_user_id.
     *
     * @return HasManyThrough<BadgeEvent, BadgeUser, $this>
     */
    public function badgeEvents(): HasManyThrough
    {
        return $this->hasManyThrough(BadgeEvent::class, BadgeUser::class);
    }

    /**
     * Check if this user has the Game Master role (subscription-gated).
     */
    public function isGM(): bool
    {
        return $this->hasRole('Game Master');
    }

    /**
     * Check if this user has an active GM subscription (local).
     */
    public function hasGmSubscription(): bool
    {
        return $this->localSubscriptions()
            ->whereHas('membershipType', fn ($q) => $q->whereJsonContains('metadata->gm_plan', true))
            ->active()
            ->exists();
    }

    /**
     * @return HasOne<NearbyDiscoveryView, $this>
     */
    public function discoveryView()
    {
        return $this->hasOne(NearbyDiscoveryView::class);
    }

    /**
     * Users who follow this user (incoming follows).
     *
     * @return HasMany<UserRelationship, $this>
     */
    public function followers()
    {
        return $this->hasMany(UserRelationship::class, 'related_user_id')
            ->where('type', RelationshipType::Follow);
    }

    /**
     * Users this user follows (outgoing follows).
     *
     * @return HasMany<UserRelationship, $this>
     */
    public function followings()
    {
        return $this->hasMany(UserRelationship::class, 'user_id')
            ->where('type', RelationshipType::Follow);
    }

    /**
     * Users this user has blocked (outgoing blocks).
     *
     * @return HasMany<UserRelationship, $this>
     */
    public function blocks()
    {
        return $this->hasMany(UserRelationship::class, 'user_id')
            ->where('type', RelationshipType::Block);
    }

    /**
     * Users who have blocked this user (incoming blocks).
     *
     * @return HasMany<UserRelationship, $this>
     */
    public function blockedBy()
    {
        return $this->hasMany(UserRelationship::class, 'related_user_id')
            ->where('type', RelationshipType::Block);
    }

    // ── Relationship Resolution ──────────────────────

    public function isFollowing(self $user): bool
    {
        return app(SocialGraphService::class)->isFollowing($this, $user);
    }

    public function isFollowedBy(self $user): bool
    {
        return app(SocialGraphService::class)->isFollowedBy($this, $user);
    }

    public function isFriend(self $user): bool
    {
        return app(SocialGraphService::class)->isFriend($this, $user);
    }

    public function isBlockedBy(self $user): bool
    {
        return app(SocialGraphService::class)->isBlockedBy($this, $user);
    }

    public function hasBlocked(self $user): bool
    {
        return app(SocialGraphService::class)->hasBlocked($this, $user);
    }

    /**
     * @return list<mixed>
     */
    public function getAllowedOwnerIdsForProtectedContent(): array
    {
        return app(SocialGraphService::class)->getAllowedOwnerIdsForProtectedContent($this);
    }

    public function isFriendOrTeammate(self $user): bool
    {
        return app(SocialGraphService::class)->isFriendOrTeammate($this, $user);
    }

    public function getRelationshipLevel(self $user): string
    {
        return app(SocialGraphService::class)->getRelationshipLevel($this, $user);
    }

    // ── Route Model Binding ────────────────────────────

    /**
     * Use slug for route model binding so profiles resolve via /u/{slug}.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Deep link into the host app for this user when attached as a ticket
     * subject. Users are routed by slug; users without a slug (rare, legacy)
     * render without a link.
     */
    public function ticketSubjectUrl(): ?string
    {
        if ($this->slug === null || $this->slug === '') {
            return null;
        }

        return route('profile.public', $this, absolute: false);
    }

    /**
     * Resolve route binding by slug first, then fall back to UUID for backward compatibility.
     * Old /u/{uuid} URLs will still resolve while new URLs use /u/{slug}.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        if ($field !== null) {
            return parent::resolveRouteBinding($value, $field);
        }

        // Try slug first (primary resolution)
        $user = $this->where('slug', $value)->first();

        if ($user !== null) {
            return $user;
        }

        // UUID fallback for backward compatibility with old /u/{uuid} URLs
        if (Str::isUuid($value)) {
            return $this->where('id', $value)->first();
        }

        return null;
    }

    // ── Slug Generation ────────────────────────────────

    /**
     * Generate a URL-friendly slug from a name.
     * Strips emojis and special characters, lowercases, replaces spaces with hyphens.
     * Allows letters, numbers, hyphens, underscores, and dots.
     *
     * Delegates to {@see SlugService::generate()} — the single shared slug
     * algorithm (User and Location must slug byte-identically).
     */
    public static function generateSlug(string $name): string
    {
        return SlugService::generate($name);
    }

    /**
     * Generate a unique slug for the given name, appending incremental digits on collision.
     *
     * Delegates to {@see SlugService::unique()} — the single shared uniqueness
     * loop (User fallback: 'user').
     */
    public static function generateUniqueSlug(string $name, ?string $ignoreId = null): string
    {
        return SlugService::unique(static::query(), 'slug', $name, 'user', $ignoreId);
    }

    // ── Anonymization ──────────────────────────────────

    /**
     * Whether this user has been anonymized (account deleted).
     */
    public function isAnonymized(): bool
    {
        return $this->anonymized_at !== null;
    }

    /**
     * Scope: exclude anonymized users from a query.
     *
     * Use this in any query that displays user-facing lists (discovery,
     * search, directories, sitemaps) where anonymized users should not
     * appear. Do NOT use this on relationship resolution queries — those
     * need to load anonymized users normally (they show as "Deleted User").
     *
     * Usage: User::notAnonymized()->where(...)
     *
     * @param  Builder<static>  $query
     */
    public function scopeNotAnonymized(Builder $query): void
    {
        $query->whereNull('anonymized_at');
    }

    // ── Helpers ────────────────────────────────────────

    public function hasActiveMembership(): bool
    {
        return $this->subscribed() || $this->localSubscriptions()->active()->exists();
    }

    /**
     * Determine if the user has intentionally set a password.
     * OAuth-only users have password_set_at null (and possibly password null).
     */
    public function hasPasswordSet(): bool
    {
        return $this->password_set_at !== null && $this->password !== null;
    }

    public function isAdmin(): bool
    {
        return $this->hasRole('Platform Admin') || $this->hasRole('Games Admin');
    }

    public function isDisabled(): bool
    {
        return $this->is_disabled;
    }

    public function isTeamCaptain(Team $team): bool
    {
        return $this->teams()
            ->where('teams.id', $team->id)
            ->wherePivot('role', 'captain')
            ->wherePivot('status', 'active')
            ->exists();
    }

    /**
     * Determine if the user can access the Filament admin panel.
     *
     * Only global admin users (Platform Admin, Games Admin) may access the panel.
     * Resource-level access is further controlled by policies.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return app(ScopedRoleService::class)->isGlobalAdmin($this)
            || $this->hasRole('Platform Admin')
            || $this->hasRole('Service Admin');
    }

    // ── SEO ────────────────────────────────────────────

    public function getDynamicSEOData(): SEOData
    {
        $title = $this->name;

        $description = $this->bio !== null && $this->bio !== ''
            ? Str::limit(strip_tags($this->bio), 160)
            : "View {$this->name}'s profile on ".(is_string($dn = config('company.display_name')) ? $dn : '').'.';

        $mediaAvatarUrl = $this->getFirstMediaUrl('avatar', 'thumb');
        $image = $mediaAvatarUrl !== ''
            ? $mediaAvatarUrl
            : ($this->avatar_url !== '' ? $this->avatar_url : asset('images/og-default.jpg'));

        // Determine if profile is publicly indexable
        // A profile is indexable if the viewer is a stranger and can still see fields
        $resolver = app(ProfileVisibilityResolver::class);
        $guestVisibleFields = $resolver->profileFieldsVisible(null, $this);
        $robots = count($guestVisibleFields) > 0
            ? 'index, follow'
            : 'noindex, nofollow';

        $schema = null;

        // Only generate Person schema for publicly indexable profiles
        if (str_starts_with($robots, 'index')) {
            $schema = SchemaCollection::initialize();

            $person = (new SchemaPerson)
                ->name($this->name)
                ->url(route('profile.public', $this));

            if ($description !== '') {
                $person->description($description);
            }

            // Avatar image
            $avatarMediaUrl = $this->getFirstMediaUrl('avatar', 'thumb');
            $avatarUrl = $avatarMediaUrl !== '' ? $avatarMediaUrl : $this->avatar_url;
            if ($avatarUrl !== '') {
                $person->image($avatarUrl);
            }

            // GM jobTitle
            if ($this->isGM()) {
                $person->jobTitle('Game Master');
            }

            // knowsAbout from game systems they favor/run
            $gameSystemNames = array_filter(
                $this->favoriteGameSystems()
                    ->pluck('game_systems.name')
                    ->unique()
                    ->values()
                    ->toArray(),
                'is_string'
            );

            if ($gameSystemNames !== []) {
                $person->knowsAbout($gameSystemNames);
            }

            $schema->push($person->toArray());
        }

        return new SEOData(
            title: $title,
            description: $description,
            image: $image,
            robots: $robots,
            schema: $schema,
        );
    }
}
