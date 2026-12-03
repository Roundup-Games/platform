<?php

namespace App\Livewire\Venues;

use App\Models\Campaign;
use App\Models\Location;
use App\Services\LocationDisclosureService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Public venue page at /{locale}/venue/{slug} (M053/S02).
 *
 * Mirrors the proven TeamDetail full-page pattern but adds a safety-critical
 * 404 gate: only verified commercial venues render. The gate is delegated to
 * {@see LocationDisclosureService::isPublicVenuePage()} — the single named
 * authority — so the "who gets a public page" rule can never drift across
 * surfaces (this route, <x-venue-link>, and the venues sitemap all call it).
 *
 * The page is public for everyone — authenticated users are NOT redirected
 * (unlike PublicGameDetail): a venue page is a directory entry, not an
 * entity with join/apply affordances, so the public view is canonical.
 *
 * The one redirect is for merged venues (D358): a duplicate is never deleted,
 * it becomes a tombstone that keeps its slug, and an old venue URL sends the
 * visitor to the surviving venue — or 404s when that survivor has no public
 * page.
 *
 * Activity aggregation is query-time (no denormalized columns): upcoming and
 * past public sessions split on now(), plus active/completed public campaigns.
 * Each list is capped (limit 10) to bound render cost — a busy venue still
 * produces a bounded page.
 */
#[Layout('components.public-layout')]
class VenueDetail extends Component
{
    public Location $location;

    public function mount(string $slug): void
    {
        // Read past the `unmerged` global scope: a merged tombstone is
        // invisible to every listing, but its old slug must keep resolving.
        $location = Location::withoutGlobalScope('unmerged')->where('slug', $slug)->firstOrFail();

        if ($location->isMerged()) {
            $this->redirectToSurvivor($location->mergeSurvivor());

            return;
        }

        // MEM717 invariant: only verified commercial venues get a public page.
        // abort_unless keeps the failure path a standard Laravel 404 (logged by
        // the exception handler) so no private/unverified/`other` location is
        // ever reachable from an indexed route.
        abort_unless(
            app(LocationDisclosureService::class)->isPublicVenuePage($location),
            404,
        );

        $this->location = $location;
    }

    /**
     * Send a visitor who followed a merged venue's URL to that venue's
     * survivor. A survivor without a public page — unverified, no slug, or a
     * broken chain — gets the same 404 the duplicate would have got once the
     * old merge had deleted it; the gate is the single authority again so a
     * redirect can never land on a private location.
     */
    private function redirectToSurvivor(?Location $survivor): void
    {
        abort_unless(
            $survivor !== null
            && filled($survivor->slug)
            && app(LocationDisclosureService::class)->isPublicVenuePage($survivor),
            404,
        );

        $this->redirect(route('venues.detail', ['locale' => app()->getLocale(), 'slug' => $survivor->slug]), navigate: true);
    }

    public function render(): View
    {
        $this->location->load(['managedBy']);

        // Upcoming public sessions: scheduled and in the future.
        // scopePublic() filters visibility; scopeScheduled() filters status.
        $upcomingSessions = $this->location->games()
            ->with('gameSystems')
            ->public()
            ->scheduled()
            ->where('date_time', '>', now())
            ->orderBy('date_time')
            ->limit(10)
            ->get();

        // Past public sessions: any non-canceled status that already happened
        // (completed sessions are the valuable history; canceled ones excluded).
        $pastSessions = $this->location->games()
            ->with('gameSystems')
            ->public()
            ->where('status', '!=', 'canceled')
            ->where('date_time', '<=', now())
            ->orderByDesc('date_time')
            ->limit(10)
            ->get();

        // Active public campaigns currently running at the venue.
        /** @var Collection<int, Campaign> $activeCampaigns */
        $activeCampaigns = $this->location->campaigns()
            ->where('visibility', 'public')
            ->where('status', 'active')
            ->limit(10)
            ->get();

        // Completed public campaigns — venue history at the coarser campaign grain.
        /** @var Collection<int, Campaign> $completedCampaigns */
        $completedCampaigns = $this->location->campaigns()
            ->where('visibility', 'public')
            ->where('status', 'completed')
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get();

        seo()->for($this->location->entitySeoData(app()->getLocale()));

        return view('livewire.venues.venue-detail', [
            'location' => $this->location,
            'upcomingSessions' => $upcomingSessions,
            'pastSessions' => $pastSessions,
            'activeCampaigns' => $activeCampaigns,
            'completedCampaigns' => $completedCampaigns,
        ]);
    }
}
