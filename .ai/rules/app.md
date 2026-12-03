---
paths:
  - 'app/**'
---

# App

## Participant row writes are single-sourced in sanctioned modules
game_participants/campaign_participants creation and status writes are permitted only in: ParticipantLifecycle, WaitlistService, Roster, OwnerParticipantService, ParticipantService (host invites), OverflowRouter, HandlesWaitlist, HasParticipantDefaults — eight modules; CapacityService is not one of them: since M085 (D340) it writes only games.max_players, and the waitlist promotions a capacity increase triggers are WaitlistService's. Never inline a participant create/status write in a component, job, or other service — route through one of these (INV-15, enforced by scripts/check_platform_invariants.sh). Adding a new writer means deliberately extending the allowlist in that script in the same change.

## A member's home area is written single-sourced
users.home_* — a member's home area — is written only by App\Services\HomeAreaService (setHub / setNeighborhood / clear / moveHub: the onboarding area screen, the profile editor, the dashboard re-ask and the cut-over backfill all route through it) and cleared by UserAnonymizationService. Never inline a home_* write in a component, job, other service or Filament page (INV-19, enforced by scripts/check_platform_invariants.sh). The columns stay $fillable for the factory state (database/factories/UserFactory.php, outside app/), which is why the guard is a grep rather than fillable. Adding a new writer means deliberately extending the allowlist in that script in the same change.

## Outbound HTTP lives in client classes
Every external API call goes through a dedicated client class under app/Services/<Provider>/ or app/SEO/ (BggClient, SpClient, GscClient, PsiClient, DiscordWebhookClient, GeocodingService are the reference shapes): config-driven base URL/timeout/auth, one class per provider, tests fake responses via Http::fake. Agents adding a new integration copy an existing client's shape instead of inventing one. Exceptions (OAuthController, SyncCloudflareCacheRules) are listed in the arch-test allowlist in tests/Arch/ArchitectureTest.php — new outbound calls must go through a client class, never join the allowlist silently.
