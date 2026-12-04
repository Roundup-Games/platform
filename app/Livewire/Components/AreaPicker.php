<?php

namespace App\Livewire\Components;

use App\Dto\AreaHint;
use App\Models\City;
use App\Services\CityRegistryService;
use App\Services\GeocodingService;
use App\Services\Geohash;
use App\Services\HomeAreaHint;
use App\Services\HomeAreaService;
use App\Services\PostHogAnalytics;
use App\Support\GuestLocationRateLimiter;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The one component every surface uses to set a member's home area (D351,
 * D352, D353, D360, D367): onboarding, the profile and the dashboard re-ask.
 *
 * It is self-contained: it writes through HomeAreaService itself and never
 * relies on a parent listening to a child dispatch (Livewire 4 relays child
 * events through the client; D328). What it tells the world:
 *
 *  - `area-set`      { precision: hub|neighborhood, source: browser|declared, hintSource }
 *  - `area-skipped`  { hintSource }
 *  - `area-cleared`  { }
 *
 * Locked prop `mode`: onboarding (Skip is always offered), profile or
 * prompt (the dashboard re-ask; Change and Remove are offered, the re-ask
 * analytics are captured here).
 *
 * The browser bridge carries a geohash-5 cell and nothing finer: the
 * component never receives a coordinate (D360). A cell arrives through
 * #[On('guest-cell-updated')] — validated, and budgeted by the same
 * per-session/IP limiter as the guest coordinate bridge — so a client can
 * drive neither the upstream geocoder nor city_cells at will. A device that
 * finds no fix reports #[On('guest-cell-failed')].
 *
 * Geocoder calls (all cached by GeocodingService, one per second app-wide):
 * a device cell's hub (CityRegistryService::resolveForCell) and its
 * district; ONE searchCities per "Search elsewhere"; ONE searchNeighborhoods
 * per district-search submit — never per keystroke. The registry search runs
 * over our own trigram index only.
 */
class AreaPicker extends Component
{
    public const MODE_ONBOARDING = 'onboarding';

    public const MODE_PROFILE = 'profile';

    public const MODE_PROMPT = 'prompt';

    private const MODES = [self::MODE_ONBOARDING, self::MODE_PROFILE, self::MODE_PROMPT];

    /** What a typed search needs before anything is looked up. */
    private const SEARCH_MIN_LENGTH = 2;

    /**
     * The most text a search reads. No city or district name comes near it:
     * a longer value is a tampered request, not a search, and nothing
     * index-heavy (the trigram search) or upstream (the geocoder) runs for it.
     * The same budget the guest browse city has (HasGuestLocation::searchCity).
     */
    private const SEARCH_MAX_LENGTH = 200;

    /** How many registry matches the combobox lists. */
    private const REGISTRY_LIMIT = 8;

    /** Half the width of the box the district search is bounded to. */
    private const DISTRICT_BOX_KILOMETRES = 25.0;

    /** Kilometres per degree of latitude. */
    private const KILOMETRES_PER_DEGREE = 111.32;

    private const CELL_LENGTH = 5;

    /** Session flag: the dashboard re-ask was captured this session. */
    private const SESSION_REASK_SHOWN = 'area_picker.dashboard_reask_shown';

    private const EVENT_REASK_SHOWN = 'onboarding.dashboard_reask_shown';

    private const EVENT_REASK_CONFIRMED = 'onboarding.dashboard_reask_confirmed';

    // ── Locked inputs: set by the server, never by the snapshot ─────────

    #[Locked]
    public string $mode = self::MODE_ONBOARDING;

    /** The last device cell the browser reported. A geohash-5 cell, never a coordinate. */
    #[Locked]
    public ?string $deviceCell = null;

    /** The hub the device cell resolved to — the one-tap suggestion. */
    #[Locked]
    public ?string $suggestedCityId = null;

    /** @var list<string> the ranked hub list, in order */
    #[Locked]
    public array $hubIds = [];

    /** device_cell, ip_country, timezone, or null (HomeAreaHint::SOURCE_*). */
    #[Locked]
    public ?string $hintSource = null;

    /** @var list<string> ISO alpha-3 codes the hint places the member in */
    #[Locked]
    public array $countryCodes = [];

    /** ISO alpha-3 from the CF-IPCountry header, or null. */
    #[Locked]
    public ?string $countryCode = null;

    /** The member's IANA timezone (users.timezone), or null. */
    #[Locked]
    public ?string $timezone = null;

    /** The neighborhood cell waiting to be confirmed, or null at hub precision. */
    #[Locked]
    public ?string $pendingCell = null;

    /** The district the geocoder gives the pending cell's centre, when known. */
    #[Locked]
    public ?string $pendingDistrict = null;

    /** What setNeighborhood() will record for the pending cell: browser or declared. */
    #[Locked]
    public string $pendingSource = HomeAreaService::SOURCE_DECLARED;

    /** @var array<int, array<string, mixed>> what the last "Search elsewhere" found (GeocodingService City shapes) */
    #[Locked]
    public array $candidates = [];

    /** @var array<int, array<string, mixed>> what the last district search found (GeocodingService Place shapes) */
    #[Locked]
    public array $districtResults = [];

    // ── Screen state ───────────────────────────────────────────────────

    /** The hub list is showing (the suggestion was dismissed or there is none). */
    public bool $listOpen = false;

    /** The registry search text. */
    public string $search = '';

    /** A "Search elsewhere" ran for the current text. */
    public bool $elsewhereSearched = false;

    /** The hub the member picked from the list or a search, waiting for confirmation. */
    public ?string $cityId = null;

    /** The typed district text; looked up on submit only. */
    public string $district = '';

    /** The device could not place the member inside the chosen hub. */
    public bool $detectFailed = false;

    /** The member is changing a stored area: the choosing UI shows while the old area stays on record. */
    public bool $editing = false;

    public function mount(string $mode = self::MODE_ONBOARDING): void
    {
        $this->mode = in_array($mode, self::MODES, true) ? $mode : self::MODE_ONBOARDING;

        $user = Auth::user();

        $this->timezone = $user?->timezone;
        $this->countryCode = self::countryFromRequest();

        $this->applyHint(app(HomeAreaHint::class)->resolve(null, $this->countryCode, $this->timezone));

        if ($user === null || $user->hasHomeArea()) {
            return;
        }

        if ($this->mode === self::MODE_PROMPT && session(self::SESSION_REASK_SHOWN) !== true) {
            session([self::SESSION_REASK_SHOWN => true]);

            app(PostHogAnalytics::class)->capture($user, self::EVENT_REASK_SHOWN, ['hint_source' => $this->hintSource]);
        }

        $this->askForCachedCell();
    }

    // ── The browser bridge ─────────────────────────────────────────────

    /**
     * A device cell from the browser: the cached guest fix on mount, or a
     * fresh one after "Use my device location".
     *
     * Client input, so: exactly five characters of the geohash alphabet or
     * it is ignored before anything is counted or looked up; then the same
     * per-session/IP budget the guest coordinate bridge draws on, so a client
     * cannot drive upstream lookups or fill city_cells at will. A member who
     * already holds an area is not re-hinted unless they are changing it.
     */
    #[On('guest-cell-updated')]
    public function handleGuestCell(string $cell, string $source = 'unknown'): void
    {
        if (! HomeAreaHint::isValidCell($cell)) {
            return;
        }

        $user = Auth::user();

        if ($user === null || ($user->hasHomeArea() && ! $this->editing)) {
            return;
        }

        if (GuestLocationRateLimiter::tooManyUpdates($source)) {
            return;
        }

        $this->deviceCell = $cell;

        $chosen = $this->chosenCity();

        if ($chosen !== null) {
            $this->refineToDeviceCell($cell, $chosen, $source);

            return;
        }

        $this->applyHint(app(HomeAreaHint::class)->resolve($cell, $this->countryCode, $this->timezone));

        // A suggestion is the one-tap path: it takes the screen back.
        if ($this->suggestedCityId !== null) {
            $this->listOpen = false;
            $this->search = '';
            $this->candidates = [];
            $this->elsewhereSearched = false;
        }
    }

    /**
     * "Use my device location": asks the Geolocation API once. A fix comes
     * back as a cell through the bridge above; no fix at all (permission
     * denied, unavailable, unsupported) comes back as a `guest-cell-failed`
     * browser event — the same CustomEvent route, so the denial path rests
     * on nothing the success path does not.
     */
    public function useDeviceLocation(): void
    {
        $this->js(<<<'JS'
            if (window.GuestLocation) {
                const c = await window.GuestLocation.requestBrowserCell();
                if (c) {
                    window.dispatchEvent(new CustomEvent('guest-cell-updated', { detail: { cell: c.cell, source: 'browser' } }));
                } else {
                    window.dispatchEvent(new CustomEvent('guest-cell-failed'));
                }
            } else {
                window.dispatchEvent(new CustomEvent('guest-cell-failed'));
            }
        JS);
    }

    /**
     * The browser found no fix. The member keeps what they have — the hub
     * they chose, at hub precision — and may try again or type a district.
     */
    #[On('guest-cell-failed')]
    public function deviceLocationFailed(): void
    {
        $this->refuseNeighborhood('no_fix');
    }

    // ── Choosing a hub ─────────────────────────────────────────────────

    /** "Choose a different area" on the suggestion. */
    public function chooseDifferentArea(): void
    {
        $this->listOpen = true;
    }

    /**
     * The debounced registry search: our own cities by name, never the
     * geocoder. The matches are read from the current text in render(), so
     * the list is always in step with the input; this marks the list open
     * and drops elsewhere-results that belonged to the previous text.
     */
    public function searchRegistry(): void
    {
        $this->listOpen = true;
        $this->candidates = [];
        $this->elsewhereSearched = false;
    }

    public function closeRegistry(): void
    {
        $this->search = '';
        $this->candidates = [];
        $this->elsewhereSearched = false;
        $this->resetErrorBag('search');
    }

    /**
     * "Not listed? Search elsewhere": exactly ONE geocoder search, restricted
     * to the hint's country when one is known.
     */
    public function searchElsewhere(): void
    {
        $query = trim($this->search);

        if (! self::isWithinSearchLimit($query, 'search')) {
            return;
        }

        if (mb_strlen($query) < self::SEARCH_MIN_LENGTH) {
            $this->addError('search', __('location.error_area_search_too_short'));

            return;
        }

        $this->listOpen = true;

        $this->candidates = app(GeocodingService::class)
            ->searchCities($query, $this->countryCodes === [] ? null : $this->countryCodes);

        $this->elsewhereSearched = true;
    }

    /** A hub from the ranked list or the registry search. */
    public function chooseHub(string $cityId): void
    {
        $city = City::query()->whereKey($cityId)->where('hidden', false)->first();

        if ($city === null) {
            return;
        }

        $this->selectCity($city);
    }

    /** A city the geocoder found: resolved to a registry row first. */
    public function chooseCandidate(int $index): void
    {
        $candidate = $this->candidates[$index] ?? null;

        if (! is_array($candidate)) {
            return;
        }

        try {
            $city = app(CityRegistryService::class)->findOrCreateCanonical($candidate);
        } catch (InvalidArgumentException) {
            // The candidate carries no identifiable, locatable object.
            Log::info('area_picker.candidate_refused');

            return;
        }

        $this->selectCity($city);
    }

    // ── Refining to a neighborhood ─────────────────────────────────────

    /**
     * "Pin your neighborhood" on the suggestion card: the refinement of the
     * suggested hub, straight away. The one tap above it stays at hub
     * precision (D353); until this existed, the way to a neighborhood was
     * "Choose a different area" and picking the same hub again.
     *
     * The device cell that suggested the hub is still known, so it refines
     * the hub at once — the decision "Use my device location" makes after a
     * pick from the list, and nothing is stored before the member confirms.
     */
    public function refineSuggestion(): void
    {
        $suggested = $this->suggestedCity();

        if ($suggested === null) {
            return;
        }

        $this->selectCity($suggested);

        if (is_string($this->deviceCell)) {
            $this->refineToDeviceCell($this->deviceCell, $suggested, HomeAreaService::SOURCE_BROWSER);
        }
    }

    /**
     * The district search: ONE bounded geocoder request per submit — never
     * per keystroke (D360: no autocomplete against the public server).
     */
    public function searchDistrict(): void
    {
        $this->districtResults = [];

        $chosen = $this->chosenCity();
        $query = trim($this->district);

        if ($chosen === null) {
            return;
        }

        if (! self::isWithinSearchLimit($query, 'district')) {
            return;
        }

        if (mb_strlen($query) < self::SEARCH_MIN_LENGTH) {
            $this->addError('district', __('location.error_area_search_too_short'));

            return;
        }

        if ($chosen->latitude === null || $chosen->longitude === null) {
            // A legacy registry row carries no centroid until the rebuild adopts it.
            $this->addError('district', __('location.error_neighborhood_search_unavailable'));

            return;
        }

        $this->districtResults = app(GeocodingService::class)->searchNeighborhoods(
            $query,
            self::boxAround((float) $chosen->latitude, (float) $chosen->longitude),
        );
    }

    /**
     * A district the member picked: its point is snapped to a cell here and
     * confirmed at once. The service stores the cell's centre and derives
     * the district name from that centre — never the typed text.
     */
    public function chooseDistrict(int $index): void
    {
        $place = $this->districtResults[$index] ?? null;
        $chosen = $this->chosenCity();

        if (! is_array($place) || $chosen === null
            || ! is_numeric($place['latitude'] ?? null) || ! is_numeric($place['longitude'] ?? null)) {
            return;
        }

        $this->pendingCell = Geohash::tilePrefix((float) $place['latitude'], (float) $place['longitude'], self::CELL_LENGTH);
        $this->pendingDistrict = null;
        $this->pendingSource = HomeAreaService::SOURCE_DECLARED;

        $this->confirm();
    }

    // ── Writing the area ───────────────────────────────────────────────

    /**
     * Confirm: the suggestion, or the chosen hub with or without a pending
     * neighborhood cell. One write, through HomeAreaService.
     */
    public function confirm(): void
    {
        $user = Auth::user();
        $city = $this->chosenCity() ?? $this->suggestedCity();

        if ($user === null || $city === null) {
            return;
        }

        $service = app(HomeAreaService::class);

        try {
            $area = $this->pendingCell === null
                ? $service->setHub($user, $city, HomeAreaService::SOURCE_DECLARED)
                : $service->setNeighborhood($user, $city, $this->pendingCell, $this->pendingSource);
        } catch (InvalidArgumentException $e) {
            // The cell resolves to no city or to another one than the chosen
            // hub. Nothing was written: the member keeps hub precision.
            $this->refuseNeighborhood(str_contains($e->getMessage(), 'another city') ? 'other_city' : 'unresolved');

            return;
        }

        $this->dispatch('area-set', precision: $area->precision->value, source: $area->source, hintSource: $this->hintSource);

        if ($this->mode === self::MODE_PROMPT) {
            app(PostHogAnalytics::class)->capture($user, self::EVENT_REASK_CONFIRMED, [
                'precision' => $area->precision->value,
                'source' => $area->source,
            ]);
        }

        $this->resetChoosing();
        $this->editing = false;
        $this->deviceCell = null;
        $this->suggestedCityId = null;
    }

    /** Onboarding only: the screen is skippable; the dashboard asks again. */
    public function skip(): void
    {
        $this->dispatch('area-skipped', hintSource: $this->hintSource);
    }

    /** Change: back to the suggestion or the list; the stored area stays on record until a new one is confirmed. */
    public function change(): void
    {
        $this->editing = true;
        $this->startChoosing();
    }

    /** Remove: the area is cleared and the member is asked again later. */
    public function remove(): void
    {
        $user = Auth::user();

        if ($user === null || ! $user->hasHomeArea()) {
            return;
        }

        app(HomeAreaService::class)->clear($user);

        $this->dispatch('area-cleared');

        $this->editing = false;
        $this->startChoosing();
    }

    public function render(): View
    {
        return view('livewire.components.area-picker', [
            'area' => Auth::user()?->homeArea(),
            'suggested' => $this->suggestedCity(),
            'chosen' => $this->chosenCity(),
            'hubs' => $this->hubs(),
            'registryResults' => $this->registryResults(),
        ]);
    }

    // ── Internals ──────────────────────────────────────────────────────

    /** Back to the suggestion or the list: nothing chosen, the cached device cell asked for afresh. */
    private function startChoosing(): void
    {
        $this->deviceCell = null;
        $this->suggestedCityId = null;
        $this->resetChoosing();

        $this->askForCachedCell();
    }

    /**
     * Ask the browser for the cached device fix, reduced to a cell, and hand
     * it back as a browser event (the HasGuestLocation pattern). A typed
     * browse city is never a cell: getGuestCell() answers null for it.
     */
    private function askForCachedCell(): void
    {
        $this->js(<<<'JS'
            if (window.GuestLocation) {
                const c = await window.GuestLocation.getGuestCell();
                if (c) window.dispatchEvent(new CustomEvent('guest-cell-updated', { detail: c }));
            }
        JS);
    }

    /**
     * A device cell while a hub is chosen: it refines that hub when it lies
     * in it, and is refused otherwise. The district shown is the one the
     * geocoder gives the cell centre — the same lookup setNeighborhood()
     * makes later, so this only warms it.
     */
    private function refineToDeviceCell(string $cell, City $chosen, string $source): void
    {
        $hub = app(CityRegistryService::class)->resolveForCell($cell);

        if ($hub === null || ! $hub->is($chosen)) {
            $this->refuseNeighborhood($hub === null ? 'unresolved' : 'other_city');

            return;
        }

        $this->pendingCell = $cell;
        $this->pendingSource = $source === 'browser' ? HomeAreaService::SOURCE_BROWSER : HomeAreaService::SOURCE_DECLARED;

        $centre = Geohash::cellCentre($cell);

        $this->pendingDistrict = app(GeocodingService::class)->reverseDistrict($centre['lat'], $centre['lng']);
        $this->detectFailed = false;
    }

    /**
     * "Couldn't detect your neighborhood. Pick your area or try again." —
     * nothing pending, hub precision kept. The log line names the reason and
     * nothing else: no coordinate, cell or name.
     */
    private function refuseNeighborhood(string $reason): void
    {
        $this->pendingCell = null;
        $this->pendingDistrict = null;
        $this->detectFailed = true;

        Log::info('area_picker.neighborhood_refused', ['reason' => $reason]);
    }

    private function selectCity(City $city): void
    {
        $this->cityId = $city->id;
        $this->listOpen = true;
        $this->pendingCell = null;
        $this->pendingDistrict = null;
        $this->pendingSource = HomeAreaService::SOURCE_DECLARED;
        $this->district = '';
        $this->districtResults = [];
        $this->detectFailed = false;
        $this->resetErrorBag('district');
    }

    private function resetChoosing(): void
    {
        $this->cityId = null;
        $this->listOpen = false;
        $this->pendingCell = null;
        $this->pendingDistrict = null;
        $this->pendingSource = HomeAreaService::SOURCE_DECLARED;
        $this->district = '';
        $this->districtResults = [];
        $this->candidates = [];
        $this->search = '';
        $this->elsewhereSearched = false;
        $this->detectFailed = false;
        $this->resetErrorBag(['search', 'district']);
    }

    private function applyHint(AreaHint $hint): void
    {
        $this->suggestedCityId = $hint->suggested?->id;
        $this->hubIds = array_values(array_map(static fn (City $city): string => $city->id, $hint->hubs->all()));
        $this->hintSource = $hint->source;
        $this->countryCodes = $hint->countryCodes;
    }

    private static function countryFromRequest(): ?string
    {
        $header = request()->header('CF-IPCountry');

        return is_string($header) ? HomeAreaHint::country($header) : null;
    }

    private function suggestedCity(): ?City
    {
        return $this->visibleCity($this->suggestedCityId);
    }

    private function chosenCity(): ?City
    {
        return $this->visibleCity($this->cityId);
    }

    private function visibleCity(?string $id): ?City
    {
        if ($id === null) {
            return null;
        }

        return City::query()->whereKey($id)->where('hidden', false)->first();
    }

    /**
     * The ranked hub list in hint order.
     *
     * @return Collection<int, City>
     */
    private function hubs(): Collection
    {
        if ($this->hubIds === []) {
            return new Collection;
        }

        $cities = City::query()->whereKey($this->hubIds)->where('hidden', false)->get()->keyBy->getKey();

        return new Collection(array_values(array_filter(
            array_map(fn (string $id): ?City => $cities->get($id), $this->hubIds),
            fn (?City $city): bool => $city !== null,
        )));
    }

    /**
     * Cities by name over our own registry: the normalised exact match (and
     * alias rules) first, then trigram similarity. Never the geocoder. The
     * search itself is CityRegistryService::searchByName() — the one name
     * search every surface shares.
     *
     * @return Collection<int, City>
     */
    private function registryResults(): Collection
    {
        // The trigram search runs on every render of the list: an over-long
        // text never reaches it.
        if (! self::isWithinSearchLimit($this->search)) {
            return new Collection;
        }

        return app(CityRegistryService::class)->searchByName($this->search, self::REGISTRY_LIMIT);
    }

    /**
     * Whether a typed text is short enough to be searched. An action that is
     * handed a longer one is refused silently — only a tampered client sends
     * one — and says so in the log, by field and length: never the text.
     */
    private static function isWithinSearchLimit(string $text, ?string $field = null): bool
    {
        if (mb_strlen(trim($text)) <= self::SEARCH_MAX_LENGTH) {
            return true;
        }

        if ($field !== null) {
            Log::info('area_picker.search_refused', [
                'field' => $field,
                'length' => mb_strlen($text),
            ]);
        }

        return false;
    }

    /**
     * The box the district search is bounded to: 25 km around the hub's
     * centroid in every direction, clipped to the globe.
     *
     * @return array{minLat: float, maxLat: float, minLng: float, maxLng: float}
     */
    private static function boxAround(float $latitude, float $longitude): array
    {
        $latDelta = self::DISTRICT_BOX_KILOMETRES / self::KILOMETRES_PER_DEGREE;
        $lngDelta = self::DISTRICT_BOX_KILOMETRES / (self::KILOMETRES_PER_DEGREE * max(cos(deg2rad($latitude)), 0.01));

        return [
            'minLat' => max($latitude - $latDelta, -90.0),
            'maxLat' => min($latitude + $latDelta, 90.0),
            'minLng' => max($longitude - $lngDelta, -180.0),
            'maxLng' => min($longitude + $lngDelta, 180.0),
        ];
    }
}
