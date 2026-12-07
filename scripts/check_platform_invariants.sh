#!/usr/bin/env bash
#
# Guardrail: platform invariant checks — the "rule of one" for query shapes
# and logic that encode security or race-sensitivity rules.
#
# Background: the 2026-10 sustainability audit found the platform's most
# dangerous debt was not bad code but DUPLICATED critical logic whose copies
# drift: the connection-aware visibility clause existed 4x (one copy had
# already re-implemented itself), the nearby-games geohash scaffold 5x (the
# trending copy had silently dropped its capacity filter), the slug
# transliteration map 2x, the share-token predicate 3x, and the share-link
# join pipeline 3x. Every copy was consolidated to exactly one definition;
# this script keeps them at one.
#
# Each check is HIGH-PRECISION (low false-positive) so it can gate CI:
#   INV-1  visibility rule      → only VisibleToScope defines scopeVisibleTo
#   INV-2  bounding-box clause  → no inline whereBetween on a lat/lng column
#                                 anywhere in app/; the tile box lives only
#                                 in Geohash::applyBounds / applyNeighbourhood
#                                 and the radius box only in
#                                 ProximityQuery::applyBoundingBox
#   INV-3  nearby scaffold      → scopeNearbyOpen defined only on Game
#   INV-4  slug algorithm       → transliteration only in SlugService
#   INV-5  share-token check    → hash_equals token compare only in the trait
#   INV-6  join pipeline        → both detail components route joins through
#                                 ShareLinkJoinService (no inline transactions)
#   INV-7  removed footguns stay removed (demo --force, inspire, queueAction,
#                                 one-off backfill signatures)
#   INV-8  webhook secret       → unconfigured secret refuses the route
#                                 (site degrades; never processes unverified)
#   INV-9  no reflection into app internals from tests (use real APIs;
#                                 LegacyLocationJsonLeakTest's ReflectionClass
#                                 read of buildEventPlace is allowlisted)
#   INV-10 uuid PK generation     -> ids are assigned only by the
#                                 HasPlatformUuid trait (uuidv7); no model
#                                 hand-rolls ->id = (string) Str::...
#   INV-11 morph writers          -> raw *_type writes/queries use
#                                 getMorphClass()/whereMorphedTo, never
#                                 get_class()/::class constants
#   INV-12 city cluster identity  -> locations cluster through the city
#                                 registry (CityRegistryService + FK);
#                                 Str::slug string-matching on location
#                                 city outside the registry splits data
#   INV-13 entity SEO rendering   -> seo()->for() receives an SEOData
#                                 from HasEntitySeo::entitySeoData()
#                                 (or an explicit SEOData), never a bare
#                                 model (the retired seo-table row layer)
#   INV-14 country intake         -> country fields use CountrySelect /
#                                 App\Support\Country (ISO 3166-1
#                                 alpha-3), never free-text inputs
#   INV-16 discovery interface     -> DiscoveryQueryService's public surface
#                                 is the D251/D254 contract (results/curated,
#                                 getRecommendations, the two builders, the
#                                 three test-contract helpers) and the only
#                                 external builder consumer is the landing
#                                 service — new feed features enter through
#                                 results()/curated(), never new public
#                                 methods or page-local pipelines
#   INV-15 participant writes     -> game_participants/campaign_participants
#                                 creation + status writes live only in
#                                 sanctioned modules (D161 rule-of-one):
#                                 ParticipantLifecycle (the join intake),
#                                 WaitlistService, Roster,
#                                 OwnerParticipantService,
#                                 ParticipantService (host invites),
#                                 OverflowRouter, HandlesWaitlist,
#                                 HasParticipantDefaults boot defaults
#   INV-17 temporal typing         -> temporal constructor properties on
#                                 notifications, jobs, mailables, and DTOs
#                                 are CarbonInterface (or epoch int for wire
#                                 formats) — never pre-rendered strings or
#                                 string unions (D292/D295)
#   INV-18 participant fixtures   -> under tests/ a hand-rolled participant
#                                 ::create() (a literal class, the shared
#                                 trait's $participantClass, or any bare
#                                 $variable::create() in a file that names
#                                 a participant class as a value) carries
#                                 'Hand-rolled on purpose:' on one of the
#                                 three lines above — participant rows
#                                 come from the factories (D341/D342)
#   INV-19 home-area writes       -> users.home_* (a member's position) is
#                                 written only in HomeAreaService and
#                                 cleared in UserAnonymizationService; the
#                                 columns are $fillable for the factory
#                                 state, so a stray write is a grep, not
#                                 a type (D351, M086)
#   INV-20 currency sign          -> an amount is written by
#                                 format_currency() and a label's sign is
#                                 currency_symbol(), both reading the one
#                                 currency in config/cashier.php; '$', '€'
#                                 or 'USD' is never a string of its own in
#                                 code, a view, a script or a translation
#
# Scope: app/, resources/, routes/, tests/ as noted per check. Patterns use
# fixed strings where possible (grep -F) to stay bash-safe.
#
# Requires: grep (no rg dependency). Any unexpected hit is a HARD FAIL.
# Scope caveat: these greps are tripwires, not boundaries — multi-hop builder
# chains and novel write shapes can evade them. The sanctioned-module
# allowlist is the policy; review enforces what grep cannot see.
#
# Run:    composer invariants
# Gates:  scripts/git/pre-commit.sh (whenever PHP is staged), the CI
#         "Platform Invariants" job and composer ci-mirror. No bypass short
#         of skipping the commit hook; invoke explicitly or via CI.

set -uo pipefail

RED=$(printf '\033[0;31m')
GRN=$(printf '\033[0;32m')
YLW=$(printf '\033[0;33m')
NC=$(printf '\033[0m')

failures=0

fail() {
    echo "  ${RED}FAIL${NC} $1"
    failures=$((failures + 1))
}

pass() {
    echo "  ${GRN}ok${NC}   $1"
}

# --- INV-1: the visibility rule lives only in VisibleToScope ----------------
# Allowlist: EventAnnouncement::scopeVisibleTo is a DIFFERENT rule — event-
# scoped disclosure levels (all/registered/private, gated on confirmed
# registration or event-management permission) — not the connection-aware
# public/protected/private content rule. It is intentionally its own scope.
holders=$(grep -rl "function scopeVisibleTo" app/ 2>/dev/null | grep -v 'app/Models/EventAnnouncement.php' | sort)
expected=$'app/Models/Concerns/VisibleToScope.php'
if [ "$holders" = "$expected" ]; then
    pass "INV-1 visibility scope defined only in VisibleToScope"
else
    fail "INV-1 scopeVisibleTo must be defined ONLY in app/Models/Concerns/VisibleToScope.php (found: $(echo "$holders" | tr '\n' ' ')). Re-implementing the visibility clause inline is how discovery and dashboards drift apart — compose ->visibleTo(\$user) instead."
fi
if grep -rq "buildVisibilityClause" app/ 2>/dev/null; then
    fail "INV-1 buildVisibilityClause must not return — visibility is scopeVisibleTo (VisibleToScope trait)"
else
    pass "INV-1 no buildVisibilityClause re-implementation"
fi

# --- INV-2: the bounding-box clause lives in exactly two homes ---------------
# Geohash::applyBounds / applyNeighbourhood carry the TILE box (they take the
# coordinate columns as parameters, so they never spell a literal column) and
# ProximityQuery::applyBoundingBox() carries the RADIUS box (center + radius).
# A file that spells whereBetween on a literal lat/lng column is an inline
# copy of one of them. The pattern is qualifier-optional on purpose: until
# M086/S10-T04 a qualified-only pattern never saw three unqualified radius
# copies (venue search, discovery proximity, a dead Location scope).
bbox_copies=$(grep -rlE "whereBetween\(['\"]([a-z_]+\.)?(latitude|longitude|home_latitude|home_longitude)['\"]" app/ 2>/dev/null | sort)
if [ -z "$bbox_copies" ]; then
    pass "INV-2 no inline bounding-box clause (tile box: Geohash::applyBounds / applyNeighbourhood; radius box: ProximityQuery::applyBoundingBox)"
else
    fail "INV-2 inline bounding box found in: $(echo "$bbox_copies" | tr '\n' ' '). Compose Geohash::applyBounds / Geohash::applyNeighbourhood (tile) or ProximityQuery::applyBoundingBox (center + radius); never re-implement the clause."
fi
bbox_helpers=$(grep -rlE "function (applyBounds|applyNeighbourhood|applyBox)\(" app/ 2>/dev/null | sort)
if [ "$bbox_helpers" = "app/Services/Geohash.php" ]; then
    pass "INV-2 tile bbox helpers (applyBounds, applyNeighbourhood) defined only in Geohash"
else
    fail "INV-2 the tile bbox clause must live in Geohash::applyBounds / Geohash::applyNeighbourhood only (found: $(echo "$bbox_helpers" | tr '\n' ' ')). Compose the helpers; never re-implement the clause."
fi
radius_helpers=$(grep -rlE "function applyBoundingBox\(" app/ 2>/dev/null | sort)
if [ "$radius_helpers" = "app/Services/ProximityQuery.php" ]; then
    pass "INV-2 radius bbox helper (applyBoundingBox) defined only in ProximityQuery"
else
    fail "INV-2 the radius bbox clause must live in ProximityQuery::applyBoundingBox only (found: $(echo "$radius_helpers" | tr '\n' ' ')). Compose the helper; never re-implement the clause."
fi

# --- INV-3: the nearby-games scaffold is Game::scopeNearbyOpen --------------
scaffold=$(grep -rl "function scopeNearbyOpen" app/ 2>/dev/null | sort)
if [ "$scaffold" = "app/Models/Game.php" ]; then
    pass "INV-3 scopeNearbyOpen defined only on Game"
else
    fail "INV-3 scopeNearbyOpen must stay on Game only (found: $(echo "$scaffold" | tr '\n' ' ')). Dashboard computers compose it; never copy the join/bbox/window SQL."
fi

# --- INV-4: slug transliteration lives only in SlugService ------------------
translit=$(grep -rl "function transliterate" app/ 2>/dev/null | sort)
if [ "$translit" = "app/Services/SlugService.php" ]; then
    pass "INV-4 transliteration defined only in SlugService"
else
    fail "INV-4 transliterate() found in: $(echo "$translit" | tr '\n' ' '). User and Location MUST slug byte-identically — the map lives once, in SlugService."
fi

# --- INV-5: the share-token predicate lives only in HasShareToken -----------
if grep -rq 'hash_equals($this->share_token' app/Models/Concerns/HasShareToken.php \
    && ! grep -rq 'hash_equals($this->share_token' app/Models/Game.php app/Models/Campaign.php app/Models/Event.php app/Models/Team.php 2>/dev/null; then
    pass "INV-5 share-token timing-safe compare only in HasShareToken"
else
    fail "INV-5 hasValidShareToken()/hash_equals token compare drifted out of App\\Models\\Concerns\\HasShareToken — keep the predicate in the trait applied by Game and Campaign."
fi

# --- INV-6: joins route through ShareLinkJoinService ------------------------
for component in app/Livewire/Games/GameDetail.php app/Livewire/Campaigns/CampaignDetail.php; do
    if grep -q "ShareLinkJoinService" "$component"; then
        pass "INV-6 $(basename "$component") routes joins through ShareLinkJoinService"
    else
        fail "INV-6 $component no longer references ShareLinkJoinService — the lock-guarded join pipeline (lockForUpdate + short-link revalidation + capacity + overflow + approved_at) must exist exactly once, in that service."
    fi
done
if grep -rq "DB::transaction" app/Livewire/Games/GameDetail.php app/Livewire/Campaigns/CampaignDetail.php 2>/dev/null; then
    fail "INV-6 inline DB::transaction returned to a detail component — join/capacity mutations belong in services (ShareLinkJoinService / ParticipantLifecycle / CapacityService)."
else
    pass "INV-6 no inline join transactions in detail components"
fi

# --- INV-7: removed footguns stay removed -----------------------------------
footguns=0
grep -rq "queueAction" resources/ public/sw.js 2>/dev/null && { fail "INV-7 offline-queue queueAction resurrected (dropped by decision — the SW queue had zero callers)"; footguns=1; }
grep -q "{--force : Skip environment check}" app/Console/Dev/DemoSeedCommand.php 2>/dev/null && { fail "INV-7 demo:seed --force prod bypass resurrected (registration is environment-gated in AppServiceProvider)"; footguns=1; }
grep -rq "Inspiring::quote" routes/ 2>/dev/null && { fail "INV-7 inspire scaffold command resurrected"; footguns=1; }
for sig in "location:migrate" "location:add-geohash" "users:backfill-slugs" "locations:backfill-slugs" "migrate:share-tokens" "short-links:hash-ips"; do
    grep -rq "'$sig\|$sig " app/Console/Commands/ 2>/dev/null && { fail "INV-7 retired one-off command signature '$sig' re-registered in app/Console/Commands (deleted by decision; recover from git history if a migration must re-run)"; footguns=1; }
done
[ "$footguns" = "0" ] && pass "INV-7 removed footguns stay removed"

# --- INV-8: unconfigured Paddle webhooks are refused at the route -----------
# With PADDLE_WEBHOOK_SECRET absent, Cashier skips VerifyWebhookSignature
# entirely — the production /paddle/webhook route must refuse traffic
# (EnsurePaddleWebhookConfigured) instead of processing unverified payloads.
# The site itself degrades, it does not block: AppServiceProvider logs the
# boot-time warning instead of throwing.
if grep -q "cashier.webhook_secret" app/Http/Middleware/EnsurePaddleWebhookConfigured.php \
    && grep -qF "abort(503" app/Http/Middleware/EnsurePaddleWebhookConfigured.php \
    && grep -q "EnsurePaddleWebhookConfigured" routes/web.php \
    && grep -q "cashier.webhook_secret" app/Providers/AppServiceProvider.php; then
    pass "INV-8 unconfigured webhook secret refuses /paddle/webhook (route-level) + boot warning"
else
    fail "INV-8 unconfigured-secret handling drifted: the EnsurePaddleWebhookConfigured middleware (abort 503 when cashier.webhook_secret is empty in production), its routes/web.php wiring, or the AppServiceProvider boot warning is missing. Production must never process unverified Paddle payloads — and must not fail boot either: the site runs, the route refuses."
fi

# --- INV-9: no reflection into app internals from tests ---------------------
refl=$(grep -rln "new \\\\ReflectionMethod" tests/ 2>/dev/null | sort)
if [ -z "$refl" ]; then
    pass "INV-9 no ReflectionMethod in tests"
else
    fail "INV-9 ReflectionMethod found in: $(echo "$refl" | tr '\n' ' '). Tests must exercise real APIs (HTTP endpoints, services) — reflection tests break on refactor while asserting nothing about behavior."
fi


# --- INV-10: primary-key id generation lives only in HasPlatformUuid ------
# D170: RFC 9562 uuidv7 for owned ids via the framework HasUuids trait.
# Any hand-rolled id assignment in a model is a regression to the
# pre-D170 state (43 duplicated creating hooks, mixed v4/comb schemes).
hits=$(grep -rn -- "->id = (string) Str::" app/Models/ 2>/dev/null | sort)
if [ -z "$hits" ]; then
    pass "INV-10 no hand-rolled PK id assignment in app/Models (HasPlatformUuid only)"
else
    fail "INV-10 hand-rolled id assignment found (use App\\Models\\Concerns\\HasPlatformUuid): $(echo "$hits" | tr '\n' ' ')"
fi

# --- INV-14: country intake is a select, never free text ------------------
# D173: TextInput::make('country') reintroduces ISO-2/mixed-case values
# that split country grouping; every Filament surface uses CountrySelect.
hits=$(grep -rn "TextInput::make('country')" app/Filament/ 2>/dev/null | grep -vE ":[0-9]+:\s*(\*|//)" | sort)
if [ -z "$hits" ]; then
    pass "INV-14 no free-text country inputs in Filament (CountrySelect only)"
else
    fail "INV-14 free-text country input found (use App\Filament\Components\CountrySelect): $(echo "$hits" | tr '\n' ' ')"
fi

# --- INV-13: entity SEO renders through HasEntitySeo, not the seo table ---
# D172: a bare seo()->for($model) call reads the retired single-language
# seo-table row layer and silently bypasses the per-locale curated
# overrides. Model SEO must resolve via entitySeoData(locale).
hits=$(grep -rnE "seo\(\)->for\(\s*\\$" app/ --include='*.php' 2>/dev/null | grep -v "entitySeoData" | grep -vE ":[0-9]+:\s*(\*|//)" | sort)
if [ -z "$hits" ]; then
    pass "INV-13 no bare-model seo()->for() calls (HasEntitySeo::entitySeoData only)"
else
    fail "INV-13 seo()->for() called with a model (use \$model->entitySeoData(app()->getLocale())): $(echo "$hits" | tr '\n' ' ')"
fi

# --- INV-12: city clusters resolve through the registry, not strings ------
# D171: cluster membership lives in locations.city_id (FK to the cities
# registry). Deriving clusters by Str::slug()-matching raw city strings
# outside CityRegistryService (the single write authority) reintroduces
# the geocoder-variant data split the registry cured.
#
# The dollar must be escaped for the shell AND for grep: "\\\$city" hands grep
# a literal "$city". A bare "\$city" hands it a mid-pattern end-anchor that
# can never match, on GNU and BSD grep alike, and the check passes vacuously
# (found in the M086 round-2 validation). app/Console/Dev is scope-excluded
# for the same reason INV-15 excludes it: the demo seeder builds canonical
# hubs from pinned identities and never clusters locations by a typed city.
hits=$(grep -rnE "Str::slug\(.{0,30}\\\$city" app/ --include='*.php' 2>/dev/null | grep -v "Services/CityRegistryService.php" | grep -v '^app/Console/Dev/' | sort)
if [ -z "$hits" ]; then
    pass "INV-12 no string-matched city clustering outside CityRegistryService (registry FK only; dev seeder excluded)"
else
    fail "INV-12 Str::slug() applied to a location city value outside CityRegistryService: $(echo "$hits" | tr '\n' ' ')"
fi

# --- INV-11: raw morph-type writes/queries go through the morph map ------
# With the enforced morph map (D170), raw FQCN strings in *_type columns
# no longer match stored alias values. Writers/readers must use
# getMorphClass()/whereMorphedTo; get_class() and ::class constants in
# morph contexts silently split the dataset.
hits=$(grep -rnE "where\('[a-z_.]+_type'\s*,\s*(get_class\(|[A-Z][A-Za-z]+::class)" app/ 2>/dev/null | grep -vE "event_type|game_type|venue_type|ticket_type|agent_type|preference_type|tool_type|bgg_type|join_source" | sort)
if [ -z "$hits" ]; then
    pass "INV-11 no raw FQCN morph-type comparisons (getMorphClass/whereMorphedTo only)"
else
    fail "INV-11 raw morph-type comparison found (use getMorphClass()/whereMorphedTo): $(echo "$hits" | tr '\n' ' ')"
fi

# --- INV-15: participant writes live only in sanctioned modules -------------
# M072: every join path (apply, share-intent, share-link game+campaign legs,
# Discord RSVP, campaign fan-out) routes through ParticipantLifecycle::
# createOrReactivate() — the join intake owns the signup cutoff, overflow
# routing, approved_at stamping, and audit columns. A participant create or
# status write anywhere else reintroduces per-path drift. Sanctioned writers
# (eight modules):
#   app/Services/ParticipantLifecycle.php    the join intake: create/reactivate,
#                                            promote, depart/kick, ban
#   app/Services/WaitlistService.php         waitlist/bench placement + promotion
#   app/Services/Roster.php                  host departures (status -> Rejected)
#   app/Services/OwnerParticipantService.php owner rows (updateOrCreate upgrade)
#   app/Services/ParticipantService.php      host-initiated invites (Pending
#                                            rows; cutoff-exempt per D124)
#   app/Services/OverflowRouter.php          overflow placement for invitees
#   app/Traits/HandlesWaitlist.php           user waitlist-leave (Rejected)
#   app/Models/Concerns/HasParticipantDefaults.php  boot defaults (created_at)
# CapacityService is deliberately absent: since M085 (D340) it writes only
# games.max_players — the waitlist promotions a capacity increase triggers
# are WaitlistService's own writes.
# Model observers stamp approved_at reactively on save (not writers). The
# dev seeder (app/Console/Dev) mass-inserts synthetic rows with raw batches
# and is scope-excluded; TeamMember rows share the ParticipantStatus enum but
# are a different table — the status check only fires on files that also carry
# game/campaign participant vocabulary.
participant_sanctioned='^app/(Services/(ParticipantLifecycle|WaitlistService|Roster|OwnerParticipantService|ParticipantService|OverflowRouter)|Traits/HandlesWaitlist|Models/Concerns/HasParticipantDefaults)\.php:'
creation_hits=$(grep -rnE "(GameParticipant|CampaignParticipant)::(create|forceCreate|updateOrCreate|firstOrCreate|firstOrNew|insert|upsert)|->participants\(\)->(create|attach|save|createMany|firstOrCreate|firstOrNew|updateOrCreate)|participantClass::(create|forceCreate|updateOrCreate|firstOrCreate|firstOrNew)|new (GameParticipant|CampaignParticipant)\(" app/ --include='*.php' 2>/dev/null | grep -v '^app/Console/Dev/' | grep -vE ':[0-9]+:\s*(\*|//)' | grep -vE "$participant_sanctioned" | sort)
if [ -z "$creation_hits" ]; then
    pass "INV-15 participant rows created only in sanctioned modules (join intake)"
else
    fail "INV-15 participant row created outside sanctioned modules: $(echo "$creation_hits" | tr '\n' ' '). Joins must route through ParticipantLifecycle::createOrReactivate(); invites/overflow/waitlist writes belong in the sanctioned services listed in the header."
fi
status_violators=''
for file in $(grep -rlE "['\"]status['\"] => (ParticipantStatus::|\\\$overflow)|->status = ParticipantStatus" app/ --include='*.php' 2>/dev/null | grep -v '^app/Console/Dev/' | sort); do
    # $casts lines ('status' => ParticipantStatus::class) are not writes;
    # TeamMember-only files share the enum but never touch participant rows.
    if grep -nE "['\"]status['\"] => (ParticipantStatus::|\\\$overflow)|->status = ParticipantStatus" "$file" | grep -v 'ParticipantStatus::class' | grep -qvE '^[0-9]+:\s*(\*|//)' \
        && grep -qE '(GameParticipant|CampaignParticipant|->participants\(\)|participantClass)' "$file" \
        && ! echo "${file}:" | grep -qE "$participant_sanctioned"; then
        status_violators="$status_violators $file"
    fi
done
if [ -z "$status_violators" ]; then
    pass "INV-15 participant status written only in sanctioned modules"
else
    fail "INV-15 participant status written outside sanctioned modules:$status_violators. Status transitions (approved/waitlisted/benched/rejected/removed) belong in the sanctioned lifecycle services listed in the header."
fi

# --- INV-15b: no raw query-builder writes to participant tables -------------
# The checks above police Eloquent vocabulary; a DB::table('game_participants')
# ->insert/update chain would slip past them. Same-line and next-line chain
# shapes are detected (longer chains can still evade — this is a tripwire,
# not a boundary; the sanctioned-module allowlist is the policy).
raw_writes=$(grep -rnE "DB::table\(['\"](game_participants|campaign_participants)['\"]\)\s*->\s*(insert|update|upsert|delete|insertUsing|updateOrInsert|increment|decrement|truncate)\(" app/ --include='*.php' 2>/dev/null | grep -v '^app/Console/Dev/')
for match_file in $(grep -rlE "DB::table\(['\"](game_participants|campaign_participants)['\"]\)\s*$" app/ --include='*.php' 2>/dev/null | grep -v '^app/Console/Dev/'); do
    line_no=$(grep -nE "DB::table\(['\"](game_participants|campaign_participants)['\"]\)\s*$" "$match_file" | head -1 | cut -d: -f1)
    if sed -n "$((line_no + 1))p" "$match_file" | grep -qE "^\s*->\s*(insert|update|upsert|delete|insertUsing|updateOrInsert)\("; then
        raw_writes="$raw_writes
$match_file:$line_no: (participant-table write chained on the next line)"
    fi
done
if [ -z "$raw_writes" ]; then
    pass "INV-15 no raw query-builder writes to participant tables"
else
    fail "INV-15 participant tables written via DB::table(): $(echo "$raw_writes" | tr '\n' ' '). Route through the sanctioned lifecycle services (ParticipantLifecycle et al.) — raw chains bypass every Eloquent guard."
fi

# --- INV-15c: no bare-string participant status writes -----------------------
# The enum-based status check misses 'status' => 'approved' literals. Same
# file-level participant-vocabulary discriminator as the enum check; the
# applications tables and cache arrays legitimately use these strings too,
# which is why the vocabulary gate (not the literal) is load-bearing.
raw_status_files=''
for file in $(grep -rlE "[\"]status[\"] => [\"](approved|pending|waitlisted|benched|rejected|removed)[\"]" app/ --include="*.php" 2>/dev/null | grep -v "^app/Console/Dev/" | sort); do
    if grep -qE "(GameParticipant|CampaignParticipant|->participants\(\)|participantClass)" "$file" \
        && ! echo "${file}:" | grep -qE "$participant_sanctioned"; then
        raw_status_files="$raw_status_files $file"
    fi
done
if [ -z "$raw_status_files" ]; then
    pass "INV-15 participant status not written as bare strings"
else
    fail "INV-15 bare-string participant status write in:$raw_status_files. Use ParticipantStatus enum values — sanctioned lifecycle services never write raw strings."
fi

# --- INV-16: DiscoveryQueryService interface contract (D251/D254) -----------
# The discovery module's whole point (M072/S03) is that feed policy lives in
# one pipeline: a caller of a raw builder silently misses everything around
# it (mode constraints, MERGE_HYDRATION_CAP, merge-key ordering, gathering
# cap, merge/pagination) — the drift class S03 removed. Two tripwires:
#   (a) the public method set is exactly the recorded contract — widening it
#       needs a decision (D251/D254) in the same change;
#   (b) the five seam methods' only external app/ consumer is the landing
#       service's buildGamesQuery ride (D250) — a second consumer is a
#       routing decision: route through results()/curated() or record it.
dqs_public=$(grep -oE 'public (static )?function [A-Za-z_]+' app/Services/DiscoveryQueryService.php | awk '{print $NF}' | grep -v '^__construct$' | sort -u)
expected_dqs=$'applyGatheringCap\nbuildCampaignsQuery\nbuildGamesQuery\ncurated\ngetProximityCampaignDistances\ngetRecommendations\norderCampaignsByMergeKey\nresults'
if [ "$dqs_public" = "$expected_dqs" ]; then
    pass "INV-16 DiscoveryQueryService public surface matches the D251/D254 contract"
else
    fail "INV-16 DiscoveryQueryService public surface drifted (D251/D254). Expected exactly: applyGatheringCap, buildCampaignsQuery, buildGamesQuery, curated, getProximityCampaignDistances, getRecommendations, orderCampaignsByMergeKey, results. Found: $(echo "$dqs_public" | tr '\n' ' '). New feed features enter through results()/curated() — or record the widening as a decision in the same change."
fi
dqs_callers=$(grep -rnE -e "->(buildGamesQuery|buildCampaignsQuery|applyGatheringCap|getProximityCampaignDistances|orderCampaignsByMergeKey)\(" app/ --include='*.php' 2>/dev/null | grep -v 'app/Services/DiscoveryQueryService.php' | cut -d: -f1 | sort -u)
expected_dqs_callers=$'app/Services/GameSystemLandingService.php'
if [ "$dqs_callers" = "$expected_dqs_callers" ]; then
    pass "INV-16 discovery seam methods consumed externally only by the landing service"
else
    fail "INV-16 discovery seam methods have callers outside the contract: $(echo "$dqs_callers" | tr '\n' ' '). A second builder consumer bypasses mode scoping, the hydration cap, and merge ordering — route through results()/curated() or record the exception as a decision in the same change."
fi

# --- INV-17: temporal data at serialization boundaries is Carbon, not strings --
# D292/D295: a temporal value typed string on a notification, job, mailable,
# or DTO freezes the enqueue-time locale/timezone into every later render —
# the M081 "German participant reads an English-formatted deadline" bug
# class. Temporal constructor properties are typed CarbonInterface (the
# nullable variants included); epoch integers are the sanctioned wire format
# (PushPayload::$timestamp). Pre-rendered strings and string unions fail.
# Waivers: none — the WaitlistPromoted deploy-boundary union was removed
# after the 2026-11-18 deploy drained the pre-M081 queue (zero failed jobs
# at cutover). A future waiver needs a removal criterion in this comment.
temporal_waivers='^$'
# Property-declaration shapes, single-quoted so the ERE escapes survive
# shell expansion. The \\$ sigil anchors the match to a property NAME —
# without it, body identifiers like date_time in query strings tripwire.
temporal_string_re='public (readonly )?string \$[A-Za-z_]*([Dd]eadline|At$|_at$|[Dd]ate([A-Z_]|$)|[Dd]ate[Tt]ime$|[Tt]imestamp$|[Tt]ime$|_time$)'
temporal_union_re='public (readonly )?(Carbon\|string|string\|Carbon)[ ?]'
temporal_string_hits=$(grep -rnE "$temporal_string_re" app/Notifications/ app/Jobs/ app/Mail/ app/Dto/ --include='*.php' 2>/dev/null | grep -vE ':[0-9]+:\s*(\*|//|/\*)' | grep -vE "$temporal_waivers" | sort)
temporal_union_hits=$(grep -rnE "$temporal_union_re" app/Notifications/ app/Jobs/ app/Mail/ app/Dto/ --include='*.php' 2>/dev/null | grep -vE ':[0-9]+:\s*(\*|//|/\*)' | grep -vE "$temporal_waivers" | sort)
if [ -z "$temporal_string_hits" ] && [ -z "$temporal_union_hits" ]; then
    pass "INV-17 temporal boundary properties are CarbonInterface (or epoch int), never strings"
else
    fail "INV-17 temporal data typed as string at a serialization boundary: $(echo "$temporal_string_hits $temporal_union_hits" | tr '\n' ' '). Type it CarbonInterface (resolve locale/timezone per recipient at render time — format_date) or epoch int for wire formats; a string union is transitional and needs a time-boxed waiver in this script."
fi

# --- INV-18: participant fixtures come from the recipes ----------------------
# M085 (D341/D342): a participant row in a test is built by
# GameParticipant::factory() / CampaignParticipant::factory() — one recipe for
# the default row (player, Approved, attendance left NULL), named states for
# everything else. A hand-rolled ::create() restates the recipe by hand and
# drifts from it, so the few that remain must say why, on one of the three
# lines above the call:  // Hand-rolled on purpose: <key it omits, why>
# Two tripwires, one marker rule:
#   (a) the two literal classes plus $participantClass — the alias the shared
#       trait (tests/Traits/CreatesGameInstances.php) builds game AND campaign
#       rows through; without it the pattern is blind to that file;
#   (b) any other bare $variable::create( in a file that names a participant
#       class as a VALUE ((GameParticipant|CampaignParticipant)::class) — the
#       dataset shape of ShareLinkJoinTest ($model by dataset), which no
#       literal-class pattern can see. Files that only call the class
#       statically never carry the ::class token, so (b) is quiet for them:
#       Cashier's $subscriptionModel/$customerModel creates and every other
#       model stay outside it.
# `::factory()->create(` does not match: the pattern needs ::create( directly
# after the class expression. Comment lines are skipped — after the
# indentation a //, * or # — because prose quotes the call
# (tests/Feature/Dashboard/ActionCenterIntegrationTest.php). Quote-agnostic
# like the INV-15 status check: no pattern depends on ' vs ". Not policed, by
# the slice's rule (C): $entity->participants()->create([ (the relation
# supplies the entity key), ::create($variable), firstOrCreate/updateOrCreate
# and DB::table(...)->insert() rows. A class reached through a helper, a
# string FQCN or getRelated() is likewise outside what grep can see.
inv18_literal_re='(GameParticipant|CampaignParticipant|\$participantClass)::create\('
inv18_dynamic_re='\$[A-Za-z_][A-Za-z0-9_]*::create\('
inv18_comment_re=':[0-9]+:[[:space:]]*(//|\*|#)'
inv18_hits=$(grep -rnE "$inv18_literal_re" tests/ --include='*.php' 2>/dev/null | grep -vE "$inv18_comment_re")
for inv18_file in $(grep -rlE '(GameParticipant|CampaignParticipant)::class' tests/ --include='*.php' 2>/dev/null | sort); do
    inv18_hits="$inv18_hits
$(grep -nE "$inv18_dynamic_re" "$inv18_file" | sed "s|^|$inv18_file:|" | grep -vE "$inv18_comment_re")"
done
inv18_keys=$(echo "$inv18_hits" | grep -E '^[^:]+:[0-9]+:' | cut -d: -f1,2 | sort -u)
inv18_total=$(echo "$inv18_keys" | grep -c '.')
inv18_unmarked=''
for inv18_hit in $inv18_keys; do
    inv18_file=${inv18_hit%%:*}
    inv18_line=${inv18_hit##*:}
    inv18_window_start=$((inv18_line - 3))
    [ "$inv18_window_start" -lt 1 ] && inv18_window_start=1
    inv18_window_end=$((inv18_line - 1))
    if [ "$inv18_window_end" -ge "$inv18_window_start" ] && sed -n "${inv18_window_start},${inv18_window_end}p" "$inv18_file" | grep -qF 'Hand-rolled on purpose:'; then
        continue
    fi
    inv18_unmarked="$inv18_unmarked $inv18_hit"
done
if [ -z "$inv18_unmarked" ]; then
    pass "INV-18 participant fixtures come from the recipes ($inv18_total hand-rolled create(s), each stating why)"
else
    fail "INV-18 hand-rolled participant create with no 'Hand-rolled on purpose:' reason on the three lines above:$inv18_unmarked. Build the row with GameParticipant::factory()/CampaignParticipant::factory() (a named state for anything but the recipe row), or mark the call '// Hand-rolled on purpose: <key it omits, why>'."
fi

# --- INV-19: a member's home area is written only where it belongs ----------
# M086 (D351): the home_* columns are a member's position. HomeAreaService is
# the single writer — the onboarding area screen, the profile editor, the
# dashboard re-ask and the cut-over backfill all go through it — and
# UserAnonymizationService clears them with the rest of the profile. The nine
# columns are $fillable because the factory state (UserFactory::homeArea, in
# database/factories — outside app/) fills them directly, so nothing else
# stops a future User::update([...]) from moving a member: this tripwire does.
# The dev seeder (app/Console/Dev) is scope-excluded, as INV-15 excludes it.
# Array-key and property assignments are policed; the $casts lines in
# User.php are not writes. Multi-hop chains with variable arrays can evade
# this — the allowlist is the policy; review enforces what grep cannot see.
home_sanctioned='^app/Services/(HomeAreaService|UserAnonymizationService)\.php:'
home_writes=$(grep -rnE "['\"]home_(city_id|precision|latitude|longitude|geohash_4|geohash_5|district|source|set_at)['\"]\s*=>|->home_(city_id|precision|latitude|longitude|geohash_4|geohash_5|district|source|set_at)\s*=[^=]" app/ --include='*.php' 2>/dev/null | grep -v '^app/Console/Dev/' | grep -vE ':[0-9]+:\s*(\*|//)' | grep -vE "^app/Models/User\.php:[0-9]+:\s*'home_[a-z_0-9]+'\s*=>\s*('[^']*'|[A-Za-z\\]+::class),?\s*$" | grep -vE "$home_sanctioned" | sort)
if [ -z "$home_writes" ]; then
    pass "INV-19 home-area columns written only in HomeAreaService / UserAnonymizationService"
else
    fail "INV-19 home-area column written outside HomeAreaService / UserAnonymizationService: $(echo "$home_writes" | tr '\n' ' '). A member's position is HomeAreaService's to write (setHub / setNeighborhood / clear / moveHub); anonymisation clears it; the factory state lives in database/factories."
fi

# --- INV-20: a currency sign is written in one place only --------------------
# The platform has one currency (config/cashier.php). An amount is written by
# format_currency(), and a sign by currency_symbol(). A sign written into code
# or a template decides the currency of an amount where it is shown, and the
# page then disagrees with what is charged: until 2026-12-07 an English page
# showed a euro fee in dollars, because the sign followed the reader's
# language. Policed: '$', '€' or 'USD' as a string of its own anywhere in
# app/, the views, the scripts and the translations, except its one home; and
# a dollar before a figure in the views, the scripts and the translations
# (app/ is left out of that one: there "$1" is a regular-expression
# replacement). Comment lines are not policed, as INV-15 does not police them.
# Waivers: none. The one home is the sign table in app/helpers.php.
currency_home_re='^app/helpers\.php:'
currency_sign_re="['\"](\\$|€|USD)['\"]"
currency_comment_re=':[0-9]+:[[:space:]]*(//|\*|/\*|#|\{--)'
currency_hits=$(grep -rnE "$currency_sign_re" app/ resources/views/ resources/js/ lang/ --include='*.php' --include='*.js' 2>/dev/null \
    | grep -vE "$currency_home_re" \
    | grep -vE "$currency_comment_re")
currency_copy_hits=$(grep -rnE '\$[[:space:]]?[0-9]' resources/views/ resources/js/ lang/ --include='*.php' --include='*.js' 2>/dev/null \
    | grep -vE "$currency_comment_re")
if [ -z "$currency_hits" ] && [ -z "$currency_copy_hits" ]; then
    pass "INV-20 currency sign written only by currency_symbol(); amounts by format_currency()"
else
    fail "INV-20 currency sign hard-coded: $(echo "$currency_hits $currency_copy_hits" | tr '\n' ' '). An amount goes through format_currency() and a label's sign through currency_symbol(): the currency is the platform's (config/cashier.php), never a reader's language."
fi

# --- Summary ----------------------------------------------------------------
echo
if [ "$failures" -gt 0 ]; then
    echo "${RED}${failures} platform invariant(s) violated.${NC} See .ai/ or the audit decisions: each invariant names the single canonical home for the rule."
    exit 1
fi
echo "${GRN}All platform invariants hold.${NC}"
exit 0
