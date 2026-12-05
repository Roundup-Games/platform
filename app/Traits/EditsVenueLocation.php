<?php

namespace App\Traits;

use App\Dto\VenueSearchResult;
use App\Exceptions\VenueCandidateUnavailable;
use App\Models\City;
use App\Models\Location;
use App\Services\VenueIntakeService;
use App\Services\VenueSearchService;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The location control of the inline edit modals (GamesPage, CampaignsPage):
 * venue search and the place intake (M086/S05-T04, D358).
 *
 * The modal never writes to `locations`, and neither does a search. A host
 * who picks a place that does not exist yet holds only a server-held key; the
 * place comes into existence when the edit is saved, through
 * VenueIntakeService — the same intake the create forms use — and only there
 * ({@see resolvedEditLocationId()}). Cancelling the modal discards the key
 * and creates nothing.
 *
 * Two modes:
 * 1. Venue search — the stored places the host may reuse (VenueSearchService:
 *    every verified venue, a suggested place two owners have used, and the
 *    host's own; alphabetical, no proximity in a modal). Choosing one sets the
 *    row id.
 * 2. Address ("add a place") — the host types a name, address and city; ONE
 *    geocoder search shows up to five candidates, and choosing one keeps its
 *    key. A search that finds nothing is never a dead end: "Use this name as
 *    entered" keeps an empty key, which the save resolves into a place
 *    without coordinates.
 *
 * Requires the consuming Livewire component to define:
 * - public ?string $edit_location_id = null;
 * - public string $edit_location_instructions = '';
 * - public string $edit_location_name = '';
 * - public string $edit_location_city = '';
 * - public string $edit_location_address = '';
 * - public string $edit_venue_query = '';
 * - public array $edit_venue_results = [];
 * - public bool $edit_venue_searched = false;
 * - public string $edit_address_mode = 'venue'; // venue | address
 * - public string $edit_place_name = '';
 * - public string $edit_place_address = '';
 * - public string $edit_place_city = '';
 * - #[Locked] public ?string $edit_place_search_key = null;
 * - public array $edit_place_candidates = [];
 * - public bool $edit_place_searched = false;
 * - public ?string $edit_candidate_key = null;
 * - public ?string $editingGameId or $editingCampaignId (for the implicit auth guard)
 * and to reset every one of them when the modal closes.
 */
trait EditsVenueLocation
{
    /** How many geocoder candidates one search shows. */
    private const EDIT_CANDIDATE_LIMIT = 5;

    // ── Mode 1: a stored venue ─────────────────────────

    /**
     * Search the places the host may reuse by text query.
     * Returns up to 8 results, ordered alphabetically (no proximity in edit modals).
     */
    public function editSearchVenues(): void
    {
        if (! $this->requireEditContext()) {
            return;
        }

        $this->edit_venue_results = app(VenueSearchService::class)
            ->search(lat: null, lng: null, query: $this->edit_venue_query, limit: 8, host: authenticatedUser())
            ->map(function (VenueSearchResult $v) {
                return [
                    'id' => $v->id,
                    'name' => $v->name,
                    'city' => $v->city,
                    'address' => $v->address,
                    'venue_type' => $v->venueType,
                    'distance_km' => $v->distanceKm,
                ];
            })->values()->all();
        $this->edit_venue_searched = true;
    }

    /**
     * Select a stored place — a verified venue, or a suggested place the host
     * may reuse — as the edit-modal's location. It replaces any place that was
     * pending, the text typed towards one included: nothing of that place is
     * left for a later save to read as a place still waiting to be chosen. No
     * row is written.
     */
    public function editSelectVenue(string $venueId): void
    {
        if (! $this->requireEditContext()) {
            return;
        }

        $venue = app(VenueSearchService::class)->findVenue($venueId, authenticatedUser());
        if ($venue === null) {
            return;
        }

        $this->editDiscardPlace();
        $this->edit_location_id = $venue->id;
        $this->edit_location_name = $venue->name;
        $this->edit_location_city = $venue->city ?? '';
        $this->edit_location_address = $venue->address ?? '';
        $this->edit_venue_results = [];
        $this->edit_venue_searched = false;
        $this->edit_venue_query = '';
    }

    /**
     * Clear the selected location in the edit modal — a stored venue, or a
     * place that was only chosen: its key is dropped and nothing is created.
     */
    public function editClearLocation(): void
    {
        if (! $this->requireEditContext()) {
            return;
        }

        $this->edit_location_id = null;
        $this->edit_location_name = '';
        $this->edit_location_city = '';
        $this->edit_location_address = '';
        $this->edit_candidate_key = null;
        $this->editDiscardPlaceSearch();
    }

    /**
     * Open the modal's location control on an entity's venue: the stored row
     * (a merged one included — it keeps resolving), and no pending place. A
     * key left over from an earlier modal session is dropped here, so it can
     * never ride along with another entity's edit.
     */
    protected function editShowLocation(?string $locationId, ?Location $location): void
    {
        $this->edit_location_id = $locationId !== null && $locationId !== '' ? $locationId : null;
        $this->edit_location_name = $location->name ?? '';
        $this->edit_location_city = $location->city ?? '';
        $this->edit_location_address = $location->address ?? '';
        $this->editDiscardPlace();
    }

    // ── Mode 2: add a place ────────────────────────────

    /**
     * ONE geocoder search. The candidates stay on the server under a key bound
     * to the host; the state keeps that key and the text to show. No row is
     * written.
     */
    public function editSearchPlace(): void
    {
        if (! $this->requireEditContext()) {
            return;
        }

        $this->validate($this->editPlaceRules());

        $results = array_slice(
            app(VenueIntakeService::class)->searchPlaceCandidates(
                trim($this->edit_place_name),
                self::editTextOrNull($this->edit_place_address),
                self::editTextOrNull($this->edit_place_city),
                $this->editPlaceCountry(),
                authenticatedUser(),
            ),
            0,
            self::EDIT_CANDIDATE_LIMIT,
        );

        $this->edit_place_search_key = app(VenueIntakeService::class)
            ->storeCandidates($results, self::editHostKey());
        $this->edit_place_candidates = array_map(
            static fn (array $candidate): array => [
                'name' => $candidate['name'],
                'display_name' => $candidate['display_name'],
            ],
            $results,
        );
        $this->edit_place_searched = true;
    }

    /**
     * The host picked a candidate: the ONE candidate is stored server-side and
     * the modal keeps only its key. No row exists yet — the save resolves it.
     */
    public function editChoosePlace(int $index): void
    {
        if (! $this->requireEditContext()) {
            return;
        }

        $chosen = $this->edit_place_search_key === null
            ? null
            : (app(VenueIntakeService::class)->candidate($this->edit_place_search_key, self::editHostKey())[$index] ?? null);

        if ($chosen === null) {
            // The search results expired (or were never there): ask for the search again.
            $this->editDiscardPlaceSearch();
            $this->addError('edit_place_name', __('location.error_place_no_longer_available'));

            return;
        }

        $this->editConfirmPlace(
            app(VenueIntakeService::class)->storeCandidates([$chosen], self::editHostKey()),
            $chosen['name'],
            null,
        );
    }

    /**
     * The geocoder found nothing (or nothing right): keep the typed text. An
     * empty candidate list is stored server-side; the save resolves it into a
     * place without coordinates, named and addressed as typed.
     */
    public function editUseTypedPlace(): void
    {
        if (! $this->requireEditContext()) {
            return;
        }

        foreach (array_keys($this->editPlaceRules()) as $field) {
            $this->validateOnly($field, $this->editPlaceRules());
        }

        // The address line of a typed place: what the host typed, with the city
        // when one was typed — the row the save creates has no separate city.
        $parts = array_filter(
            [self::editTextOrNull($this->edit_place_address), self::editTextOrNull($this->edit_place_city)],
            static fn (?string $part): bool => $part !== null,
        );

        $this->editConfirmPlace(
            app(VenueIntakeService::class)->storeCandidates([], self::editHostKey()),
            trim($this->edit_place_name),
            $parts === [] ? null : implode(', ', $parts),
        );
    }

    /**
     * Switch between venue and address mode in the edit modal. The place search
     * results go with the switch: the other mode never shows them stale.
     */
    public function editSetAddressMode(string $mode): void
    {
        if (in_array($mode, ['venue', 'address'], true)) {
            $this->edit_address_mode = $mode;
            $this->editDiscardPlaceSearch();
        }
    }

    // ── The save ───────────────────────────────────────

    /**
     * The location id the edit saves with: the stored venue's row, or — for a
     * place that does not exist yet — the row the intake resolves or creates
     * now. Call it inside the save's transaction and as late as possible: a
     * place is created only when the edit is actually saved, and an edit that
     * is refused afterwards (the agreement lock) takes the new row back with it.
     *
     * The modal's state is left alone on success: the key stays until the save
     * has gone through, so a refused save can simply be retried.
     *
     * @throws ValidationException when the key can no longer be resolved, or when a place was typed but never chosen — nothing is written
     */
    protected function resolvedEditLocationId(): ?string
    {
        $key = $this->edit_candidate_key;

        if ($key === null || $key === '') {
            // A place the host typed in the address tab but never chose — no
            // candidate, no "as entered" — is not a venue yet. Saving would keep
            // the old venue as if nothing had been typed, or (after the ✕) drop
            // the venue and lose the text without a word: the save waits until
            // the host chooses. A stored venue picked in the venue tab is a
            // choice, so the tab decides.
            if ($this->edit_address_mode === 'address' && trim($this->edit_place_name) !== '') {
                throw ValidationException::withMessages(['edit_place_name' => __('location.error_place_not_chosen')]);
            }

            return $this->edit_location_id;
        }

        try {
            return to_string_id(app(VenueIntakeService::class)
                ->resolveOrCreatePlace($key, authenticatedUser(), $this->edit_location_name, self::editTextOrNull($this->edit_location_address))
                ->getKey());
        } catch (VenueCandidateUnavailable|InvalidArgumentException) {
            // Unknown, expired or foreign key: the choice is dropped so the host
            // starts over; the message lands on the location field.
            $this->edit_candidate_key = null;
            $this->edit_location_name = '';
            $this->edit_location_city = '';
            $this->edit_location_address = '';

            throw ValidationException::withMessages(['edit_location_id' => __('location.error_place_no_longer_available')]);
        }
    }

    // ── Internals ──────────────────────────────────────

    /**
     * Make a place the modal's pending choice: only the key and the text are
     * kept; the row comes with the save.
     */
    private function editConfirmPlace(string $key, string $label, ?string $address): void
    {
        $this->edit_candidate_key = $key;
        $this->edit_location_id = null;
        $this->edit_location_name = $label;
        $this->edit_location_city = '';
        $this->edit_location_address = $address ?? '';
        $this->editDiscardPlaceSearch();
    }

    /**
     * What a typed place may hold in the modal. The save carries its address
     * as one text — the street and the city, "Torstraße 1, Berlin" — capped
     * at 255 characters by the edit form, which shows no error for that
     * field; the two parts are bounded here instead, where the host can see
     * the message: 200 + ", " + 50 never reaches the form's cap.
     *
     * @return array<string, array<int, string>>
     */
    private function editPlaceRules(): array
    {
        return [
            'edit_place_name' => ['required', 'string', 'max:255'],
            'edit_place_address' => ['nullable', 'string', 'max:200'],
            'edit_place_city' => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * Drop a pending place entirely: the key, what was typed towards it and
     * what the last search showed.
     */
    private function editDiscardPlace(): void
    {
        $this->edit_candidate_key = null;
        $this->edit_place_name = '';
        $this->edit_place_address = '';
        $this->edit_place_city = '';
        $this->editDiscardPlaceSearch();
    }

    /**
     * Drop what the last place search showed; the typed text stays.
     */
    private function editDiscardPlaceSearch(): void
    {
        $this->edit_place_search_key = null;
        $this->edit_place_candidates = [];
        $this->edit_place_searched = false;
    }

    /**
     * The country the place search starts in: the host's home area when they
     * have one, else everywhere — the typed city narrows the query already.
     */
    private function editPlaceCountry(): ?string
    {
        $hostCityId = authenticatedUser()->home_city_id;

        $country = $hostCityId !== null
            ? City::query()->whereKey($hostCityId)->value('country')
            : null;

        return is_string($country) && $country !== '' ? $country : null;
    }

    /**
     * The member the server-held candidate lists are bound to.
     */
    private static function editHostKey(): ?string
    {
        return to_string_id(authenticatedUser()->getKey());
    }

    private static function editTextOrNull(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Guard: ensure an edit context is active before performing venue actions.
     * Prevents unauthorized Location creation when no entity is being edited.
     */
    private function requireEditContext(): bool
    {
        return (property_exists($this, 'editingGameId') && $this->editingGameId !== null)
            || (property_exists($this, 'editingCampaignId') && $this->editingCampaignId !== null);
    }
}
