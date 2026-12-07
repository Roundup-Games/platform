<?php

namespace App\Models;

use App\Enums\DisclosureLevel;
use App\Enums\GameStatus;
use App\Enums\GameType;
use App\Enums\JournalEntryKind;
use App\Enums\ParticipantStatus;
use App\Enums\Visibility;
use App\Models\Concerns\HasAgreementLock;
use App\Models\Concerns\HasCapacity;
use App\Models\Concerns\HasEntitySeo;
use App\Models\Concerns\HasPlatformUuid;
use App\Models\Concerns\HasShareToken;
use App\Models\Concerns\VisibleToScope;
use App\Services\AttendanceService;
use App\Services\Geohash;
use App\Services\LocationDisclosureService;
use App\Services\ShortLinkService;
use App\Traits\ResolvesCoverImage;
use App\Traits\StringMorphMediaKey;
use Database\Factories\GameFactory;
use Escalated\Laravel\Concerns\PresentsAsTicketSubject;
use Escalated\Laravel\Contracts\TicketSubject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RalphJSmit\Laravel\SEO\SchemaCollection;
use RalphJSmit\Laravel\SEO\Support\HasSEO;
use RalphJSmit\Laravel\SEO\Support\SEOData;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\SchemaOrg\Event as SchemaEvent;
use Spatie\SchemaOrg\EventStatusType;
use Spatie\SchemaOrg\Offer;
use Spatie\SchemaOrg\Person as SchemaPerson;
use Spatie\SchemaOrg\Place;
use Spatie\SchemaOrg\PostalAddress;
use Spatie\SchemaOrg\Thing;
use Spatie\Translatable\HasTranslations;
use Throwable;

/**
 * @property Carbon|null $date_time
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string $hub_item_type
 * @property Carbon $hub_sort_at
 * @property Carbon|null $signup_cutoff_at
 * @property Carbon|null $reminder_sent_at
 * @property Carbon|null $reminder_24h_sent_at
 * @property bool $has_recap_entry via withExists('recapEntry as has_recap_entry') — the cheap week-view recap check
 * @property Carbon|null $share_token_expires_at
 * @property Carbon|null $attendance_window_opens_at
 * @property Carbon|null $attendance_window_closes_at
 * @property Carbon|null $attendance_resolved_at
 * @property string|null $recreates_game_id
 * @property Carbon|null $recreate_declared_at
 * @property GameType|null $game_type
 * @property Visibility|null $visibility
 * @property GameStatus|null $status
 * @property bool $bench_mode
 * @property int|null $pending_count
 * @property int|null $approved_count
 * @property string|null $pivot_role
 * @property string|null $pivot_status
 * @property array<string, mixed>|null $location
 * @property array<string, mixed>|null $safety_rules
 * @property list<string>|null $vibe_flags
 * @property string|null $discoverable_type
 * @property int|null $discoverable_sort_key
 * @property int|null $discoverable_gathering_rank
 * @property float|null $distance_km
 * @property BadgeUser|null $author_chip runtime attribute attached in bulk by BadgesDisplayService::attachAuthorChips() (D237) — the game-listing author chip hold, null when the host holds no whitelisted badge
 */
class Game extends Model implements HasMedia, TicketSubject
{
    use HasAgreementLock;
    use HasCapacity;
    use HasEntitySeo;

    /** @use HasFactory<GameFactory> */
    use HasFactory;

    use HasPlatformUuid;
    use HasSEO;
    use HasShareToken;
    use HasTranslations;

    // Spatie MediaLibrary: host-uploaded cover images. StringMorphMediaKey
    // overrides media() so the varchar(36) model_id column compares correctly
    // against this model's string PK. Mirrors GameSystem's trait resolution.
    use InteractsWithMedia;
    use PresentsAsTicketSubject;
    use ResolvesCoverImage;
    use StringMorphMediaKey {
        StringMorphMediaKey::media insteadof InteractsWithMedia;
        // Our cover collection/conversion definitions override Spatie's empty
        // HasMedia stubs; class-body precedence is unavailable because we pull
        // them in via a shared trait, so resolve the collisions here.
        ResolvesCoverImage::registerMediaCollections insteadof InteractsWithMedia;
        ResolvesCoverImage::registerMediaConversions insteadof InteractsWithMedia;
    }

    /** @use VisibleToScope<static> */
    use VisibleToScope;

    /**
     * Deep link into the host app for this game when attached as a ticket
     * subject. Uses the public game detail route.
     */
    public function ticketSubjectUrl(): ?string
    {
        return route('games.detail', $this, absolute: false);
    }

    /** @var array<int, string> */
    public array $translatable = ['name', 'description', 'seo_title', 'seo_description'];

    protected $keyType = 'string';

    public $incrementing = false;

    // bench_mode is GM-gated on create (CreateGame).
    // If an edit/update flow is added later, it MUST also gate bench_mode to GM users.
    // See CreateGame::save() for the reference implementation.
    protected $attributes = [
        'bench_mode' => false,
    ];

    /**
     * Write-side bridge for the dropped game_system_id anchor column and the
     * dropped game_systems JSON array.
     *
     * Legacy mass-assignment (notably factory create([... 'game_system_id' =>
     * $id]) and create([... 'game_systems' => [...]]) overrides, which run
     * under unguarded and bypass $fillable) would otherwise hit the dropped
     * columns at INSERT. setGameSystemIdAttribute() and
     * setGameSystemsAttribute() capture those ids here; the created() hook
     * syncs them to the gameSystems pivot after persist. App write paths use
     * gameSystems()->sync() directly and never populate this.
     *
     * @var list<string>
     */
    protected array $pendingGameSystemIds = [];

    protected $fillable = [
        'id',
        'owner_id', 'campaign_id', 'event_id', 'name', 'date_time',
        'description', 'host_note', 'expected_duration', 'price', 'language', 'location', 'location_id', 'location_instructions',
        'status', 'game_type', 'minimum_requirements', 'visibility', 'safety_rules',
        'min_players', 'max_players', 'experience_level', 'complexity', 'vibe_flags',
        'reminder_sent_at', 'reminder_24h_sent_at', 'min_reliability_preference',
        'seo_title', 'seo_description',
        'share_token', 'share_token_expires_at', 'bench_mode',
        'attendance_window_opens_at', 'attendance_window_closes_at',
        'attendance_resolved_at', 'attendance_resolution_method',
        'signup_cutoff_at',
        // Bridge: the dropped game_system_id / game_systems columns are captured
        // by setGameSystemIdAttribute / setGameSystemsAttribute and synced to
        // the gameSystems pivot. Kept fillable so legacy mass-assignment
        // (Game::create(['game_system_id' => $id]) and factory overrides)
        // continues to work.
        'game_system_id', 'game_systems',
        // Linked recreate (D318/D319): the replacement's link to its cancelled
        // predecessor. The predecessor's pending "Recreate with changes"
        // declaration (recreate_declared_at) is deliberately NOT fillable: it is
        // what waives a late-cancel offence, and only the cancel flow stamps it
        // — as a property assignment, never from a payload.
        'recreates_game_id',
    ];

    protected function casts(): array
    {
        return [
            'date_time' => 'datetime',
            'expected_duration' => 'float',
            'price' => 'float',
            'location' => 'array',
            'minimum_requirements' => 'array',
            'safety_rules' => 'array',
            'min_players' => 'integer',
            'max_players' => 'integer',
            'complexity' => 'decimal:2',
            'vibe_flags' => 'array',
            'game_type' => GameType::class,
            'visibility' => Visibility::class,
            'status' => GameStatus::class,
            'reminder_sent_at' => 'datetime',
            'reminder_24h_sent_at' => 'datetime',
            'min_reliability_preference' => 'decimal:2',
            'share_token' => 'string',
            'share_token_expires_at' => 'datetime',
            'bench_mode' => 'boolean',
            'attendance_window_opens_at' => 'datetime',
            'attendance_window_closes_at' => 'datetime',
            'attendance_resolved_at' => 'datetime',
            'attendance_resolution_method' => 'string',
            'signup_cutoff_at' => 'datetime',
            'recreate_declared_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Write-side bridge: route any legacy game_system_id mass-assignment
        // (captured by setGameSystemIdAttribute) to the gameSystems pivot.
        // Fires after INSERT so belongsToMany::sync() has a real id to attach.
        static::created(function (self $game) {
            if ($game->pendingGameSystemIds !== []) {
                $game->gameSystems()->sync($game->pendingGameSystemIds);
                $game->load('gameSystems');
            }
        });

        static::updated(function (self $game) {
            if ($game->wasChanged('status') && in_array($game->status?->value, ['completed', 'canceled'], true)) {
                app(ShortLinkService::class)->expireLinksForEntity($game);

                // Expire all active, non-pinned bulletins for this game.
                // Pinned bulletins (the one-shot Epilogue, M071 S03) survive
                // completion AND any completed->canceled re-transition.
                GameBulletin::whereBelongsTo($game)
                    ->where('is_pinned', false)
                    ->where(function ($q) {
                        $q->whereNull('expires_at')
                            ->orWhere('expires_at', '>', now());
                    })
                    ->update(['expires_at' => now()]);

                Log::info('Game bulletins expired on game completion', [
                    'game_id' => $game->id,
                    'new_status' => $game->status->value,
                ]);
            }

            // A cancelled replacement ends a linked recreate (D318/D319). The
            // predecessor's offence stays waived, which is accepted for now
            // (D333): this signal is what makes that reviewable. Logged from
            // the model so every cancel path emits it — the owner's, Filament,
            // a moderation takedown, anonymisation. A failed signal must never
            // fail the cancellation.
            if ($game->wasChanged('status') && $game->status === GameStatus::Canceled && $game->recreates_game_id !== null) {
                try {
                    app(AttendanceService::class)->noteCancelledReplacement($game);
                } catch (Throwable $e) {
                    Log::error('recreate.signal_failed', [
                        'game_id' => $game->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        });
    }

    // ── Relationships ──────────────────────────────────

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * The event umbrella this table is hosted at, when any.
     *
     * A "table" is just a regular Game whose event_id points at the hosting
     * Event (R059): hosting changes neither ownership nor lifecycle, and the
     * FK is nullOnDelete so losing the umbrella detaches — never destroys —
     * the game.
     *
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * Every GameSystem offered by this game, including multi-system Gatherings.
     *
     * Canonical belongsToMany pivot backed by game_game_system (replaces the
     * former game_systems JSON array + cached game_system_id anchor). Eager-load
     * with Game::with('gameSystems') so feed pages don't N+1.
     *
     * @return BelongsToMany<GameSystem, $this>
     */
    public function gameSystems(): BelongsToMany
    {
        // orderBy slug so the "representative first system" accessors
        // (getGameSystemAttribute / getGameSystemIdAttribute / resolveCoverUrl)
        // are deterministic across queries and cache refreshes, rather than
        // depending on unpredictable pivot row return order.
        //
        // NOTE: order by `slug` (a real varchar column), NOT `name` — name is a
        // JSONB Spatie-translatable column, and PostgreSQL rejects `ORDER BY name`
        // under `SELECT DISTINCT` (and json has no equality operator at all).
        // slug is alphabetical, deterministic, and present in every select list.
        return $this->belongsToMany(GameSystem::class, 'game_game_system')
            ->orderBy('game_systems.slug');
    }

    /**
     * Whether this game offers more than one system (a multi-system Gathering).
     */
    public function hasMultipleSystems(): bool
    {
        return $this->gameSystems->count() > 1;
    }

    /**
     * Representative GameSystem accessor (bridge for the former BelongsTo anchor).
     *
     * Returns the first offered system, or null when the game has none. Kept so
     * ~20 secondary Blade reads ($entity->gameSystem?->name) and the OG/hero
     * cover-image pick continue to work without per-template migration. The
     * canonical multi-system surface is the gameSystems() relation; callers that
     * need the full set should read ->gameSystems directly.
     */
    public function getGameSystemAttribute(): ?GameSystem
    {
        return $this->gameSystems->first();
    }

    /**
     * Representative game_system_id accessor (bridge for the dropped anchor column).
     *
     * Returns the first offered system's id, or null. Kept so ~10 property reads
     * ($game->game_system_id) across CreateGame/AddSessionToCampaign/GenerateUserDataExport/
     * DashboardDiscovery continue to work. Callers needing the full set should read
     * ->gameSystems directly.
     */
    public function getGameSystemIdAttribute(): ?string
    {
        $first = $this->gameSystems->first();

        return $first !== null ? $first->id : null;
    }

    /**
     * Write-side bridge for the dropped game_system_id anchor column.
     *
     * Mirrors getGameSystemIdAttribute(): when legacy code mass-assigns
     * 'game_system_id' (notably factory create([...]) overrides, which run
     * under unguarded and bypass $fillable), capture the id here instead of
     * letting it reach the dropped column at INSERT. The created() hook then
     * syncs the captured ids to the gameSystems pivot, so the model ends up
     * associated with that system exactly as it was pre-refactor. App write
     * paths (CreateGame/AddSessionToCampaign/DemoSeed) use sync() directly
     * and never trigger this.
     */
    public function setGameSystemIdAttribute(mixed $id): void
    {
        if (is_string($id) && $id !== '' && $id !== '0') {
            $this->pendingGameSystemIds[] = $id;
        }
    }

    /**
     * Write-side bridge for the dropped game_systems JSON array column.
     *
     * Mirrors setGameSystemIdAttribute(): when legacy code mass-assigns
     * 'game_systems' (notably factory create([...]) overrides, which run
     * under unguarded and bypass $fillable), capture the ids here instead
     * of letting them reach the dropped column at INSERT. The created() hook
     * syncs the captured ids to the gameSystems pivot alongside any singular
     * game_system_id capture. null and empty arrays are no-ops (the factory
     * default-attach then supplies one system). App write paths use
     * gameSystems()->sync() directly and never trigger this.
     */
    public function setGameSystemsAttribute(mixed $systems): void
    {
        $ids = match (true) {
            is_array($systems) => $systems,
            is_string($systems) => [$systems],
            default => [],
        };

        foreach ($ids as $id) {
            if (is_string($id) && $id !== '' && $id !== '0') {
                $this->pendingGameSystemIds[] = $id;
            }
        }
    }

    /**
     * The cancelled predecessor this game replaces (linked recreate, D318/
     * D319). Carried by the NEW game; null for every unlinked game. The FK is
     * nullOnDelete, so deleting the predecessor detaches rather than fails.
     *
     * @return BelongsTo<Game, $this>
     */
    public function recreates(): BelongsTo
    {
        return $this->belongsTo(Game::class, 'recreates_game_id');
    }

    /**
     * The published replacement of this cancelled game — the inverse of
     * recreates(). Null until a replacement is published from the "Recreate
     * with changes" flow, and null for every game that was plain-cancelled.
     *
     * At most one replacement per cancelled game is enforced by the create
     * flow (recreates_game_id is deliberately not UNIQUE, so a second publish
     * from the same link degrades to an unlinked game instead of a 500); the
     * relation therefore matches at most one row. latest('created_at') keeps
     * the pick deterministic if that backstop is ever widened (same shape as
     * recapEntry()).
     *
     * @return HasOne<Game, $this>
     */
    public function recreatedBy(): HasOne
    {
        return $this->hasOne(Game::class, 'recreates_game_id')
            ->latest('created_at');
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function linkedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    /**
     * @return HasMany<GameParticipant, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(GameParticipant::class);
    }

    /**
     * @return MorphMany<Review, $this>
     */
    public function reviews(): MorphMany
    {
        return $this->morphMany(Review::class, 'reviewable');
    }

    /** @return HasMany<GameApplication, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(GameApplication::class);
    }

    /** @return HasMany<SessionDebriefing, $this> */
    public function sessionDebriefings(): HasMany
    {
        return $this->hasMany(SessionDebriefing::class);
    }

    /** @return HasMany<AttendanceReport, $this> */
    public function attendanceReports(): HasMany
    {
        return $this->hasMany(AttendanceReport::class);
    }

    /**
     * The journal entries bound to this session (M071). The campaign-level
     * journal (all entries, interludes included) lives on Campaign::journalEntries().
     *
     * @return HasMany<CampaignJournalEntry, $this>
     */
    public function journalEntries(): HasMany
    {
        return $this->hasMany(CampaignJournalEntry::class);
    }

    /**
     * The session's recap journal entry (M071/S01): the D220 source of truth
     * behind the games.recap projection. One recap per session is enforced at
     * the database level by the partial unique index
     * campaign_journal_entries_one_recap_per_session, so the relation matches
     * at most one row; latest('created_at') keeps the pick deterministic if
     * that backstop is ever widened.
     *
     * hasOne + where: recaps live in the shared campaign_journal_entries
     * table, so the kind predicate is part of the relation itself — every
     * read is scoped without manual where clauses (pattern:
     * Campaign::charter()). No ofMany(): its internal key-tiebreaker
     * aggregate (max(id)) is undefined on native uuid columns in Postgres.
     *
     * @return HasOne<CampaignJournalEntry, $this>
     */
    public function recapEntry(): HasOne
    {
        return $this->hasOne(CampaignJournalEntry::class)
            ->where('campaign_journal_entries.kind', JournalEntryKind::Recap->value)
            ->latest('created_at');
    }

    /**
     * @return HasMany<GameBulletin, $this>
     */
    public function bulletins(): HasMany
    {
        return $this->hasMany(GameBulletin::class);
    }

    /**
     * The session's Previously On draft (M071/S04, D221): at most one per
     * session (unique game_id at the database level) — the composed digest
     * awaiting, or recording, the member GM's one-click publish.
     *
     * @return HasOne<PreviouslyOnDraft, $this>
     */
    public function previouslyOnDraft(): HasOne
    {
        return $this->hasOne(PreviouslyOnDraft::class);
    }

    /**
     * The Discord card messages posted for this game (one per opted-in guild).
     * Enables create-through-relation so the publisher never plumbs
     * game_id manually (Eloquent best-practice R2).
     *
     * @return HasMany<DiscordCardMessage, $this>
     */
    public function discordCardMessages(): HasMany
    {
        return $this->hasMany(DiscordCardMessage::class);
    }

    // ── Debriefing Helpers ─────────────────────────────

    /**
     * Check if this game has debriefing-capable safety tools selected.
     */
    public function hasDebriefingTools(): bool
    {
        if (! is_array($this->safety_rules)) {
            return false;
        }

        return in_array('debriefing', $this->safety_rules, true)
            || in_array('stars-and-wishes', $this->safety_rules, true);
    }

    /**
     * Get the structured debriefing prompts based on selected safety tools.
     *
     * @return array<string, array{prompt: string, confidential?: bool}>
     */
    public function getDebriefingPrompts(): array
    {
        $prompts = [];

        if (! is_array($this->safety_rules)) {
            return $prompts;
        }

        if (in_array('debriefing', $this->safety_rules, true)) {
            $prompts['what_went_well'] = [
                'prompt' => __('games.content_debriefing_prompt_what_went_well'),
            ];
            $prompts['what_to_change'] = [
                'prompt' => __('games.content_debriefing_prompt_what_to_change'),
            ];
            $prompts['safety_concerns'] = [
                'prompt' => __('games.content_debriefing_prompt_safety_concerns'),
                'confidential' => true,
            ];
        }

        if (in_array('stars-and-wishes', $this->safety_rules, true)) {
            $prompts['star'] = [
                'prompt' => __('games.content_debriefing_prompt_star'),
            ];
            $prompts['wish'] = [
                'prompt' => __('games.content_debriefing_prompt_wish'),
            ];
        }

        return $prompts;
    }

    /**
     * Determine the primary debriefing tool type for this game.
     * Prefers 'debriefing' over 'stars-and-wishes' when both are present.
     */
    public function getDebriefingToolType(): ?string
    {
        if (! is_array($this->safety_rules)) {
            return null;
        }

        if (in_array('debriefing', $this->safety_rules, true)) {
            return 'debriefing';
        }

        if (in_array('stars-and-wishes', $this->safety_rules, true)) {
            return 'stars-and-wishes';
        }

        return null;
    }

    // ── Scopes ─────────────────────────────────────────

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePublic(Builder $query)
    {
        return $query->where('visibility', 'public');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeScheduled(Builder $query)
    {
        return $query->where('status', 'scheduled');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('date_time', '>', now())->orderBy('date_time');
    }

    /**
     * Scheduled future games the user hosts or attends as an approved
     * participant — the dashboard-schedule participation semantics
     * (DashboardScheduleService / ActionCenter). Single-sourced so the
     * MCP read tools (my.sessions, my.dashboard) ride the same predicate
     * as the web schedule and can never drift from it.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeParticipatingSchedule(Builder $query, User $user): Builder
    {
        return $query
            ->where('status', GameStatus::Scheduled->value)
            ->where('date_time', '>', now())
            ->where(function (Builder $query) use ($user): Builder {
                return $query->whereBelongsTo($user, 'owner')
                    ->orWhereHas('participants', fn ($participants) => $participants
                        ->whereBelongsTo($user)
                        ->where('status', ParticipantStatus::Approved->value));
            });
    }

    /**
     * Scope to nearby scheduled games in a geohash tile and its eight
     * neighbours.
     *
     * The shared scaffold behind the dashboard "nearby noteworthy",
     * "newcomer matches", and "trending nearby" computers: locations join +
     * neighbourhood bbox + scheduled status + 14-day window + participant_count
     * subquery. Callers compose their own exclude-sets, visibility,
     * eager-loads, limit, and scoring on top.
     *
     * The box is the tile's neighbourhood, not the tile alone (D361): a game
     * a few hundred metres across the tile edge is nearby too. Nine tiles are
     * wide, so a caller that limits the candidates must order them nearest
     * first — an unordered limit lets the far side of a neighbouring tile
     * push a nearer game out of the list.
     *
     * @param  Builder<static>  $query
     * @param  string  $geohash4  The geohash tile prefix (4 chars)
     * @param  \DateTimeInterface|null  $until  Window end (default: +14 days)
     * @param  bool  $requireCapacity  When true (default), only games with
     *                                 available spots (or unlimited capacity) pass. "Trending nearby"
     *                                 is the documented exception (requireCapacity: false) — it ranks
     *                                 by participation as social proof of activity, not as a join
     *                                 target, so full games are intentionally surfaced.
     * @return Builder<static>
     *
     * @throws \InvalidArgumentException When the tile is empty or holds a character outside the geohash alphabet
     */
    public function scopeNearbyOpen(Builder $query, string $geohash4, ?\DateTimeInterface $until = null, bool $requireCapacity = true): Builder
    {
        $participantCountSubquery = DB::table('game_participants')
            ->selectRaw('COUNT(*)')
            ->whereColumn('game_participants.game_id', 'games.id')
            ->where('game_participants.status', ParticipantStatus::Approved->value);

        $query = Geohash::applyNeighbourhood(
            $query
                ->select('games.*')
                ->selectSub($participantCountSubquery, 'participant_count')
                ->join('locations', 'games.location_id', '=', 'locations.id'),
            $geohash4,
        );

        $query
            ->where('games.status', GameStatus::Scheduled->value)
            ->where('games.date_time', '>=', now())
            ->where('games.date_time', '<=', $until ?? now()->addDays(14));

        if ($requireCapacity) {
            $query->where(function ($q) {
                $q->whereNull('games.max_players')
                    ->orWhereRaw(
                        '(SELECT COUNT(*) FROM game_participants WHERE game_participants.game_id = games.id AND game_participants.status = ?) < games.max_players',
                        [ParticipantStatus::Approved->value],
                    );
            });
        }

        return $query;
    }

    // ── Bench ──────────────────────────────────────────

    /**
     * Check if this entity uses bench mode (overflow to bench) vs waitlist (FIFO queue).
     *
     * - Standalone games: reads from the bench_mode column.
     * - Campaign sessions: always delegates to the parent campaign's bench_mode.
     *   The game's own bench_mode column is ignored — the campaign owner controls
     *   overflow behavior for all sessions uniformly.
     *
     * IMPORTANT: Callers in listing/card contexts MUST eager-load the 'campaign'
     * relationship (e.g., ->with('campaign')) before calling this method.
     * Without it, campaign sessions fall back to false (waitlist) and log a warning.
     *
     * @see DiscoveryQueryService::buildGamesQuery() — eager-loads 'campaign' for cards
     * @see GameDetail::canApply() / GameDetail::canJoinWaitlist() — single-entity, safe
     */
    public function isBenchMode(): bool
    {
        // Campaign sessions: always delegate to the campaign
        if ($this->campaign_id !== null) {
            $campaign = $this->getRelationValue('campaign');

            if ($campaign === null || ! ($campaign instanceof Campaign)) {
                Log::warning('game.is_bench_mode.campaign_not_loaded', [
                    'game_id' => $this->id,
                    'campaign_id' => $this->campaign_id,
                    'message' => 'Campaign relationship not loaded — defaulting to waitlist mode. Eager-load campaign to avoid this.',
                ]);

                return false;
            }

            return $campaign->isBenchMode();
        }

        // Standalone games: read from own column
        return $this->bench_mode;
    }

    // ── Signup Cutoff ─────────────────────────────────

    /**
     * Whether new signups for this game are blocked by an organizer-set cutoff.
     *
     * Centralizes the past-cutoff check (decision D124) so the three
     * participant-write entry points — web apply (HandlesApplicationSubmission),
     * share-link join (GameDetail::joinViaShareLink), and Discord button
     * (ProcessDiscordRsvp) — all call one predicate instead of each
     * re-implementing it. A NULL or future `signup_cutoff_at` preserves the
     * current behavior (signups open).
     *
     * IMPORTANT: this gates NEW signups only. Waitlist auto-promotion on a
     * capacity increase (CapacityService::increase → WaitlistService::promote)
     * is intentionally NOT gated here — a promotion is not a new signup, and
     * the organizer can still grow the table after the cutoff.
     */
    public function signupHasClosed(): bool
    {
        return $this->signup_cutoff_at !== null && $this->signup_cutoff_at->isPast();
    }

    // ── SEO ────────────────────────────────────────────

    public function getDynamicSEOData(): SEOData
    {
        $description = $this->description !== ''
            ? Str::limit(strip_tags($this->description), 160)
            : null;

        // Cover image via the deterministic fallback chain (S07): host-uploaded
        // cover -> representative GameSystem cover -> og-default.jpg asset.
        // Eager-loaded gameSystems (callers use ->with('gameSystems')) makes the
        // representative rung N+1-safe. 'hero' rendition (CWV 2026-11): the
        // parity triple (hero <img>, preload, og:image) shares one resolver
        // call so all three surfaces stay on the same fallback rung.
        $image = $this->resolveCoverUrl('hero');

        $isPublic = $this->visibility === Visibility::Public;
        $robots = $isPublic
            ? 'index, follow'
            : 'noindex, nofollow';

        $schema = null;

        // Only generate Event schema for public-visibility records
        if ($isPublic && $this->date_time !== null) {
            $schema = SchemaCollection::initialize();

            $event = (new SchemaEvent)
                ->name($this->name)
                ->description(Str::limit(strip_tags($this->description), 500))
                ->startDate((string) $this->date_time->toISOString())
                ->eventStatus(EventStatusType::EventScheduled)
                ->eventAttendanceMode('OfflineEventAttendanceMode');

            // Cancelled events
            if ($this->status === GameStatus::Canceled) {
                $event->eventStatus(EventStatusType::EventCancelled);
            }

            // End date from expected_duration
            if ($this->expected_duration > 0) {
                $event->endDate((string) $this->date_time->copy()->addHours($this->expected_duration)->toISOString());
            }

            // Location
            $place = $this->buildEventPlace();
            if ($place !== null) {
                $event->location($place);
            }

            // Organizer (owner as Person)
            if ($this->owner !== null) {
                $organizer = (new SchemaPerson)
                    ->name($this->owner->name);
                // The public profile route binds by slug (User::getRouteKeyName()).
                // This previously read ->username — a column that does not exist,
                // so the organizer URL was silently never emitted; strict model
                // mode surfaced the phantom attribute read.
                if ($this->owner->slug !== null && $this->owner->slug !== '') {
                    $organizer->url(route('profile.public', $this->owner));
                }
                $event->organizer($organizer);
            }

            // Maximum attendees
            if ($this->max_players > 0) {
                $event->maximumAttendeeCapacity($this->max_players);
            }

            // Free/paid
            $event->isAccessibleForFree($this->price === null || $this->price === 0.0);

            // Offers
            if ($this->price > 0) {
                $event->offers(
                    (new Offer)
                        ->price($this->price)
                        ->priceCurrency(currency_code())
                        ->availability('InStock')
                );
            }

            // schema.org about: name EVERY offered system so the full
            // multi-system offering is honest in structured data (a Gathering
            // advertising D&D + Call of Cthulhu + Blades names all three, not
            // just the anchor). Additive enrichment; single-system stays a
            // one-element list. Spatie\SchemaOrg\Type::__call stores arbitrary
            // properties, so about() is safe even when not auto-generated.
            $about = $this->gameSystems->map(function (GameSystem $sys) {
                $thing = (new Thing)->name($sys->name);
                if ($sys->slug !== null && $sys->slug !== '') {
                    $thing->identifier($sys->slug);
                }

                return $thing;
            })->values()->all();
            if ($about !== []) {
                $event->about($about);
            }

            $schema->push($event->toArray());
        }

        return new SEOData(
            title: $this->name,
            description: $description,
            image: $image,
            robots: $robots,
            schema: $schema,
        );
    }

    /**
     * Build a schema.org Place from the game's location data.
     */
    private function buildEventPlace(): ?Place
    {
        // No normalized location → no Place (fail-closed).
        if ($this->linkedLocation === null) {
            return null;
        }

        $location = $this->linkedLocation;

        // JSON-LD is a single server-rendered artifact served to EVERY viewer
        // (including crawlers), so the structured-data location MUST reflect the
        // most-restrictive (stranger) disclosure level — never more. A public
        // game at a private home would otherwise leak the host's street address
        // in the Event schema even though <x-location-display> correctly hides
        // it in the HTML body. Only a verified commercial venue (the Exact rung
        // for a stranger, via the single authority) gets a PostalAddress; every
        // other location emits NO Place so no street/locality reaches an
        // indexed route. Mirrors the Location::getDynamicSEOData is_verified
        // gate and the HTML stranger view (Area rung = "In your area").
        $level = app(LocationDisclosureService::class)->strangerPreviewLevel($location);

        if ($level !== DisclosureLevel::Exact) {
            return null;
        }

        $address = (new PostalAddress);
        if ($location->address !== null && $location->address !== '') {
            $address->streetAddress($location->address);
        }
        if ($location->city !== null && $location->city !== '') {
            $address->addressLocality($location->city);
        }
        if ($location->country !== null && $location->country !== '') {
            $address->addressCountry($location->country);
        }

        return (new Place)
            ->name($location->name)
            ->address($address);
    }
}
