<?php

namespace App\Livewire\Components;

use App\Dto\VenueSearchResult;
use App\Enums\DisclosureLevel;
use App\Models\City;
use App\Models\Location;
use App\Models\User;
use App\Services\LocationDisclosureService;
use App\Services\VenueIntakeService;
use App\Services\VenueSearchService;
use App\Support\Country;
use App\Traits\HasGuestLocation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Place picker for session forms (games, campaigns): a stored venue, or a
 * place that does not exist yet.
 *
 * The picker never writes to `locations`. A host never creates a place by
 * searching (M086/S05, D357/D358): the geocoder's candidates are chosen here,
 * the choice is held server-side, and the place comes into existence only when
 * the parent form saves, through VenueIntakeService.
 *
 * Two selection modes, one outcome — the `place-selected` event the parent
 * carries to its save:
 *
 * 1. Venue search (default) — the stored places the host may reuse
 *    (VenueSearchService: every verified venue, a suggested place two owners
 *    have used, and the host's own), proximity-ordered once guest coordinates
 *    exist. Choosing one emits the row's id.
 * 2. Add a place — the host types a name, address, city and country; ONE
 *    geocoder search shows up to five candidates. Choosing one stores that
 *    candidate server-side and keeps only its key. A search that finds nothing
 *    is never a dead end: "Use this name as entered" stores an empty candidate
 *    list, which the save resolves into a place without coordinates.
 *
 * Events:
 * - `place-selected`: { candidateKey: string|null, label: string, isVenue: bool, locationId: string|null, address: string|null }
 *      A stored venue carries its row id and no key. A new place carries a key
 *      and no row id; `address` is the typed address the save falls back to.
 * - `location-removed`: (no payload) — clears both.
 * - `location-instructions-updated`: { instructions: string }
 *
 * Listens:
 * - `place-selection-expired` — the parent could not resolve the pending key;
 *      the selection is dropped so the host starts over.
 */
class VenuePicker extends Component
{
    use HasGuestLocation;

    public const MODE_VENUE = 'venue';

    public const MODE_PLACE = 'place';

    /** How many geocoder candidates one search shows. */
    public const CANDIDATE_LIMIT = 5;

    /** The country the place form starts in when the host's home area is unknown. */
    public const DEFAULT_COUNTRY = 'DEU';

    // ── Configuration ──────────────────────────────────

    #[Locked]
    public ?string $locationId = null;

    /** Whether to show the location_instructions field */
    #[Locked]
    public bool $showInstructions = true;

    // ── The selection ──────────────────────────────────

    /**
     * The server-held key of a place that does not exist yet (null for a
     * stored venue). The client never holds more than this key.
     */
    #[Locked]
    public ?string $candidateKey = null;

    /** What the host chose, as the confirmed state shows it. */
    public string $label = '';

    /** The typed address of a fallback place; the save resolves it with the label. */
    public ?string $pendingAddress = null;

    public bool $locationConfirmed = false;

    // ── Venue Search State ─────────────────────────────

    public string $venueQuery = '';

    /** @var array<int, array<string, mixed>> */
    public array $venues = [];

    public bool $venueSearchPerformed = false;

    // ── Add a place ────────────────────────────────────

    public string $placeName = '';

    public string $placeAddress = '';

    public string $placeCity = '';

    public string $placeCountry = self::DEFAULT_COUNTRY;

    public bool $placeSearchPerformed = false;

    /** The server-held list the last search produced; read back by index when the host chooses. */
    #[Locked]
    public ?string $searchKey = null;

    /** @var array<int, array{name: string, display_name: string}> the candidates as shown — text only, never the place data */
    public array $candidates = [];

    // ── Instructions ───────────────────────────────────

    public string $locationInstructions = '';

    // ── UI State ───────────────────────────────────────

    public string $mode = self::MODE_VENUE;

    public bool $editing = false;

    // ── Lifecycle ──────────────────────────────────────

    public function mount(
        ?string $locationId = null,
        bool $showInstructions = true,
        string $locationInstructions = '',
    ): void {
        $this->locationId = $locationId !== null && $locationId !== '' ? $locationId : null;
        $this->showInstructions = $showInstructions;
        $this->locationInstructions = $locationInstructions;
        $this->placeCountry = $this->defaultCountry();

        if ($this->locationId !== null) {
            $location = Location::find($locationId);
            if ($location !== null) {
                $this->label = $location->name;
                $this->locationConfirmed = true;
            }
        }

        // Emit initial instructions state to parent
        if ($this->locationInstructions !== '') {
            $this->dispatch('location-instructions-updated', instructions: $this->locationInstructions);
        }
    }

    // ── Rules ──────────────────────────────────────────

    /**
     * The Add-a-place form. The country is validated against the alpha-3
     * standard so the geocoder never receives a code the app does not store.
     *
     * @return array<string, array<int, string|ValidationRule>>
     */
    protected function rules(): array
    {
        return [
            'placeName' => ['required', 'string', 'max:255'],
            'placeAddress' => ['nullable', 'string', 'max:255'],
            'placeCity' => ['nullable', 'string', 'max:255'],
            'placeCountry' => ['nullable', 'string', Rule::in(array_keys(Country::options()))],
        ];
    }

    // ── Venue Search Actions ───────────────────────────

    public function searchVenues(): void
    {
        $this->venueSearchPerformed = true;
        $service = app(VenueSearchService::class);

        $trimmedQuery = trim($this->venueQuery);
        $results = $service->search(
            lat: $this->guestLat,
            lng: $this->guestLng,
            query: $trimmedQuery !== '' ? $trimmedQuery : null,
            radiusKm: 50,
            limit: 20,
            host: $this->host(),
        );

        $this->venues = $results->map(fn (VenueSearchResult $v) => [
            'id' => $v->id,
            'name' => $v->name,
            'city' => $v->city,
            'address' => $v->address,
            'venue_type' => $v->venueType,
            'distance_km' => $v->distanceKm,
        ])->values()->all();
    }

    /**
     * Reuse a stored place — a verified venue, or a suggested place the host
     * may reuse: the selection is its row id, no key, no write.
     */
    public function selectVenue(string $venueId): void
    {
        $venue = app(VenueSearchService::class)->findVenue($venueId, $this->host());
        if ($venue === null) {
            $this->addError('venueQuery', __('venues.error_venue_not_found'));

            return;
        }

        $this->confirmSelection(key: null, label: $venue->name, address: null, locationId: $venue->id);
    }

    public function clearVenueSearch(): void
    {
        $this->venueQuery = '';
        $this->discardResults();
    }

    // ── Add a place ────────────────────────────────────

    /**
     * ONE geocoder search. The candidates stay on the server under a key bound
     * to the host; the state keeps that key and the text to show.
     */
    public function searchPlace(): void
    {
        // The Add-a-place form is exactly what rules() covers, so the whole
        // form is validated: the name is required, the rest bounded.
        $this->validate();

        $results = array_slice(
            app(VenueIntakeService::class)->searchPlaceCandidates(
                trim($this->placeName),
                self::textOrNull($this->placeAddress),
                self::textOrNull($this->placeCity),
                self::textOrNull($this->placeCountry),
                $this->host(),
            ),
            0,
            self::CANDIDATE_LIMIT,
        );

        $this->searchKey = app(VenueIntakeService::class)->storeCandidates($results, $this->hostKey());
        $this->candidates = array_map(
            static fn (array $candidate): array => [
                'name' => $candidate['name'],
                'display_name' => $candidate['display_name'],
            ],
            $results,
        );
        $this->placeSearchPerformed = true;
    }

    /**
     * The host picked a candidate: the ONE candidate is stored server-side and
     * the state keeps only its key. No row exists yet — the parent's save
     * resolves the key.
     */
    public function chooseCandidate(int $index): void
    {
        $chosen = $this->searchKey === null
            ? null
            : (app(VenueIntakeService::class)->candidate($this->searchKey, $this->hostKey())[$index] ?? null);

        if ($chosen === null) {
            // The search results expired (or were never there): ask for the search again.
            $this->discardResults();
            $this->addError('placeName', __('location.error_place_no_longer_available'));

            return;
        }

        $this->confirmSelection(
            key: app(VenueIntakeService::class)->storeCandidates([$chosen], $this->hostKey()),
            label: $chosen['name'],
            address: null,
            locationId: null,
        );
    }

    /**
     * The geocoder found nothing (or nothing right): keep the typed text. An
     * empty candidate list is stored server-side; the save resolves it into a
     * place without coordinates, named and addressed as typed.
     */
    public function useTypedName(): void
    {
        $this->validateOnly('placeName');

        $this->confirmSelection(
            key: app(VenueIntakeService::class)->storeCandidates([], $this->hostKey()),
            label: trim($this->placeName),
            address: $this->typedAddress(),
            locationId: null,
        );
    }

    // ── Shared Actions ─────────────────────────────────

    public function removeLocation(): void
    {
        $this->clearSelection();

        $this->dispatch('location-removed');
    }

    /**
     * The parent refused the pending key (unknown, expired or foreign): the
     * selection is gone, and the host starts over. Nothing to announce — the
     * parent already cleared its side.
     */
    #[On('place-selection-expired')]
    public function onPlaceSelectionExpired(): void
    {
        $this->clearSelection();
    }

    public function startEditing(): void
    {
        $this->editing = true;
        $this->locationConfirmed = false;
        $this->mode = self::MODE_VENUE;
        $this->discardResults();

        // Auto-search venues if we have guest location
        if ($this->hasGuestLocation()) {
            $this->searchVenues();
        }
    }

    public function cancelEditing(): void
    {
        $this->editing = false;
        $this->discardResults();

        $this->locationConfirmed = $this->hasSelection();
    }

    public function switchMode(string $mode): void
    {
        $this->mode = in_array($mode, [self::MODE_VENUE, self::MODE_PLACE], true) ? $mode : self::MODE_VENUE;

        // The other mode's results are stale here; the typed text stays.
        $this->discardResults();

        if ($this->mode === self::MODE_VENUE && $this->hasGuestLocation()) {
            $this->searchVenues();
        }
    }

    // ── Guest Location Hook ────────────────────────────

    // Override the trait listener to store guest location and auto-trigger a
    // venue search once the browser reports coordinates. Defined directly (no
    // trait-method alias) so there is a single #[On('guest-location-updated')]
    // registration — aliasing the trait method carried its #[On] attribute and
    // registered a second listener pointing at a private alias, which threw
    // BadMethodCallException. Mirrors the NearbySessions override pattern.
    //
    // The rate-limit guard (tooManyGuestLocationUpdates) is applied here too —
    // overriding the trait method shadows its body, so the M053/S1/T07
    // coordinate throttle must be re-applied explicitly (the auto-merge of
    // main's listener fix inherited main's body, which predated the limiter).
    #[On('guest-location-updated')]
    public function onGuestLocationUpdated(float $lat, float $lng, string $source = 'unknown'): void
    {
        if ($this->tooManyGuestLocationUpdates($source)) {
            return;
        }

        $this->guestLat = $lat;
        $this->guestLng = $lng;
        $this->guestLocationSource = $source;

        // Auto-trigger venue search once location arrives
        if ($this->editing && $this->mode === self::MODE_VENUE && ! $this->venueSearchPerformed) {
            $this->searchVenues();
        }
    }

    /**
     * Sync instructions to parent form whenever they change.
     */
    public function updatedLocationInstructions(string $value): void
    {
        $this->dispatch('location-instructions-updated', instructions: $value);
    }

    // ── Computed ───────────────────────────────────────

    #[Computed]
    public function selectedVenue(): ?Location
    {
        if ($this->locationId === null || ! $this->locationConfirmed) {
            return null;
        }

        return Location::find($this->locationId);
    }

    /**
     * Disclosure-consequence preview for the organizer (T08).
     *
     * Computes what a representative stranger viewer will see for the selected
     * location via LocationDisclosureService::strangerPreviewLevel(), so the
     * organizer understands the consequence of their choice before saving.
     * Returns null when nothing is selected. Mirrors addressLevel()'s guest
     * branch, so the preview can never over-disclose relative to the real
     * rendered value.
     *
     * A place that does not exist yet becomes a suggested row — unverified and
     * without a venue type — so a stranger never sees more than the area.
     *
     * @return array{level: string, address: string|null}|null
     */
    #[Computed]
    public function disclosurePreview(): ?array
    {
        if (! $this->locationConfirmed) {
            return null;
        }

        if ($this->locationId === null) {
            return $this->candidateKey === null ? null : ['level' => DisclosureLevel::Area->value, 'address' => null];
        }

        $location = $this->selectedVenue();

        if ($location === null) {
            return null;
        }

        $level = app(LocationDisclosureService::class)->strangerPreviewLevel($location);

        return [
            'level' => $level->value,
            'address' => $level === DisclosureLevel::Exact ? $location->fullAddress() : null,
        ];
    }

    #[Computed]
    public function selectedIsVenue(): bool
    {
        if ($this->locationId === null || ! $this->locationConfirmed) {
            return false;
        }

        return Location::where('id', $this->locationId)
            ->where('is_verified', true)
            ->exists();
    }

    // ── Internals ──────────────────────────────────────

    /**
     * Make a choice the parent's: one event, the same shape for a stored
     * venue and a new place.
     */
    private function confirmSelection(?string $key, string $label, ?string $address, ?string $locationId): void
    {
        $this->candidateKey = $key;
        $this->label = $label;
        $this->pendingAddress = $address;
        $this->locationId = $locationId;
        $this->locationConfirmed = true;
        $this->editing = false;
        $this->discardResults();

        $this->dispatch(
            'place-selected',
            candidateKey: $key,
            label: $label,
            isVenue: $locationId !== null,
            locationId: $locationId,
            address: $address,
        );
    }

    /**
     * Drop the selection and everything typed towards it. The country keeps
     * its default.
     */
    private function clearSelection(): void
    {
        $this->locationId = null;
        $this->candidateKey = null;
        $this->label = '';
        $this->pendingAddress = null;
        $this->locationConfirmed = false;
        $this->editing = false;
        $this->venueQuery = '';
        $this->placeName = '';
        $this->placeAddress = '';
        $this->placeCity = '';
        $this->discardResults();
    }

    /**
     * Drop what the last searches showed; the typed text stays.
     */
    private function discardResults(): void
    {
        $this->venues = [];
        $this->venueSearchPerformed = false;
        $this->candidates = [];
        $this->placeSearchPerformed = false;
        $this->searchKey = null;
    }

    private function hasSelection(): bool
    {
        return $this->locationId !== null || $this->candidateKey !== null;
    }

    /**
     * The address line of a typed place: what the host typed, with the city
     * when one was typed — the row the save creates has no separate city.
     */
    private function typedAddress(): ?string
    {
        $parts = array_filter(
            [self::textOrNull($this->placeAddress), self::textOrNull($this->placeCity)],
            static fn (?string $part): bool => $part !== null,
        );

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * The member using the picker, or null when nobody is signed in (the
     * forms require it; the picker does not).
     */
    private function host(): ?User
    {
        $host = Auth::user();

        return $host instanceof User ? $host : null;
    }

    /**
     * The member the server-held candidate lists are bound to.
     */
    private function hostKey(): ?string
    {
        $host = $this->host();

        return $host === null ? null : to_string_id($host->getKey());
    }

    /**
     * The country the place form starts in: the host's home area when they
     * have one, else the default.
     */
    private function defaultCountry(): string
    {
        $host = $this->host();

        $country = $host !== null && $host->home_city_id !== null
            ? City::query()->whereKey($host->home_city_id)->value('country')
            : null;

        return is_string($country) && $country !== '' ? $country : self::DEFAULT_COUNTRY;
    }

    private static function textOrNull(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    public function render(): View
    {
        return view('livewire.components.venue-picker');
    }
}
