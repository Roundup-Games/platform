<?php

namespace App\Livewire\Concerns;

use App\Exceptions\VenueCandidateUnavailable;
use App\Livewire\Components\VenuePicker;
use App\Models\Location;
use App\Services\VenueIntakeService;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\On;

/**
 * The place binding shared by the event forms (Events\CreateEvent and
 * Events\ManageEvent; M086/S06-T03, D362).
 *
 * The events VenuePicker's choice travels in the form next to the free-text
 * venue columns, and a place that does not exist yet is created only when
 * the form saves — through VenueIntakeService, never by the picker:
 *
 *   location_id            a stored venue the organizer reused (its row id)
 *   pending_place_key      the server-held key of a place that does not exist yet
 *   pending_place_name     the typed name, the "nothing matched" fallback
 *   pending_place_address  the typed address, the same fallback
 *
 * While a place is chosen the free-text venue inputs are read-only and show
 * what the save writes: the place's name, address, city, postal code and
 * country — the text every card and page falls back to. With no place the
 * inputs behave exactly as before (the organizer's own text) and location_id
 * stays null.
 *
 * The using component declares the public string properties venue_name,
 * venue_address, city, postal_code and country, validates placeRules() with
 * the rest of the venue step, and writes venueColumnsForSave() at save.
 */
trait BindsEventPlace
{
    public ?string $location_id = null;

    public ?string $pending_place_key = null;

    public ?string $pending_place_name = null;

    public ?string $pending_place_address = null;

    // ── Listeners ──────────────────────────────────────

    /**
     * The picker's choice: a stored venue (its row id, no key) or a place
     * that does not exist yet (a server-held key plus the typed name and
     * address the save falls back to). The read-only venue inputs then show
     * what the save writes — a stored venue's row, a pending place's typed
     * text (its address parts are fixed only when the save resolves it).
     */
    #[On('place-selected')]
    public function onPlaceSelected(?string $candidateKey, string $label, ?string $locationId, ?string $address = null): void
    {
        $this->location_id = $locationId !== null && $locationId !== '' ? $locationId : null;
        $this->pending_place_key = $candidateKey !== null && $candidateKey !== '' ? $candidateKey : null;
        $this->pending_place_name = $this->pending_place_key !== null ? $label : null;
        $this->pending_place_address = $this->pending_place_key !== null ? $address : null;

        // A pending place: its typed text. A stored venue: its row, as the
        // read-only inputs show it.
        $this->venue_name = $label;
        $this->venue_address = $address ?? '';
        $this->city = '';
        $this->postal_code = '';
        $this->country = '';

        $venue = $this->pending_place_key === null ? $this->storedPlace() : null;

        if ($venue !== null) {
            $this->venue_name = $venue->name ?? $label;
            $this->venue_address = $venue->address ?? $address ?? '';
            $this->city = $venue->city ?? '';
            $this->postal_code = $venue->postal_code ?? '';
            $this->country = $venue->country ?? '';
        }
    }

    /**
     * The picker's selection is gone; the typed venue text stays as it is,
     * so the organizer can edit it by hand.
     */
    #[On('location-removed')]
    public function onPlaceRemoved(): void
    {
        $this->location_id = null;
        $this->clearPendingPlace();
    }

    // ── State ──────────────────────────────────────────

    /**
     * Whether a place is chosen: the venue inputs then follow the place and
     * are read-only.
     */
    public function placeChosen(): bool
    {
        return $this->hasPlace();
    }

    /**
     * Point the form's location_id at the live row it stands for: an event
     * whose venue was merged carries the surviving venue from the start
     * (D358), so the picker shows it confirmed, and an event whose place is
     * gone carries none. Call it after the form fills location_id on mount.
     */
    protected function normalizeStoredPlace(): void
    {
        $place = $this->storedPlace();

        $this->location_id = $place === null ? null : to_string_id($place->getKey());
    }

    // ── Save ───────────────────────────────────────────

    /**
     * Validation for the picker's request-carried fields. The key's content
     * is the intake's to judge (resolvePlace()): an unknown, expired or
     * foreign key fails the save with the choose-again message, never a
     * format error.
     *
     * @return array<string, array<int, string>>
     */
    protected function placeRules(): array
    {
        return [
            'location_id' => ['nullable', 'uuid', 'exists:locations,id'],
            'pending_place_key' => ['nullable', 'string', 'max:64'],
            'pending_place_name' => ['nullable', 'string', 'max:255'],
            'pending_place_address' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * The place the save stores — the one moment a place comes into
     * existence (VenueIntakeService::resolveOrCreatePlace), so call it inside
     * the form's write, as late as possible. A stored venue is its row; a
     * pending key becomes a row, and the form then carries that row id so a
     * repeated save reuses it. Null when no place is chosen.
     *
     * A choice that can no longer be resolved fails the save: the pending
     * fields are dropped, the picker is reset, the choose-again message lands
     * where the picker sits and showPlacePicker() runs. Nothing is written.
     *
     * @throws ValidationException
     */
    protected function resolvePlace(): ?Location
    {
        $key = $this->pending_place_key;

        if ($key === null || $key === '') {
            $location = $this->storedPlace();

            if ($location === null && $this->hasPlace()) {
                // A stored venue the request names but that no longer resolves to a row.
                $this->refusePlace();
            }

            return $location;
        }

        try {
            $location = app(VenueIntakeService::class)->resolveOrCreatePlace(
                $key,
                authenticatedUser(),
                $this->pending_place_name,
                $this->pending_place_address,
            );
        } catch (VenueCandidateUnavailable|InvalidArgumentException) {
            $this->refusePlace();
        }

        $this->clearPendingPlace();
        $this->location_id = to_string_id($location->getKey());

        return $location;
    }

    /**
     * The free-text venue columns the save writes: the chosen place's name,
     * address, city, postal code and country — the display every card and
     * page falls back to — or, with no place, the typed text exactly as
     * before (blank is null).
     *
     * @return array{venue_name: string|null, venue_address: string|null, city: string|null, postal_code: string|null, country: string|null}
     */
    protected function venueColumnsForSave(?Location $place): array
    {
        if ($place !== null) {
            return [
                'venue_name' => $place->name,
                'venue_address' => $place->address,
                'city' => $place->city,
                'postal_code' => $place->postal_code,
                'country' => $place->country,
            ];
        }

        return [
            'venue_name' => self::textOrNull($this->venue_name),
            'venue_address' => self::textOrNull($this->venue_address),
            'city' => self::textOrNull($this->city),
            'postal_code' => self::textOrNull($this->postal_code),
            'country' => self::textOrNull($this->country),
        ];
    }

    // ── Hook ───────────────────────────────────────────

    /**
     * The chosen place could not be resolved and the save is failing. The
     * event forms are stepped and tabbed, so a message on a hidden venue step
     * is no message: the using form overrides this to show that step.
     */
    protected function showPlacePicker(): void {}

    // ── Internals ──────────────────────────────────────

    /**
     * The stored venue the form's location_id stands for: itself, or — for a
     * merged tombstone — the venue that survived the merge (D358). Null when
     * none is chosen or the row is gone.
     */
    private function storedPlace(): ?Location
    {
        $id = $this->location_id;

        if ($id === null || $id === '') {
            return null;
        }

        return Location::find($id)
            ?? Location::withoutGlobalScope('unmerged')->find($id)?->mergeSurvivor();
    }

    private function hasPendingPlace(): bool
    {
        return $this->pending_place_key !== null && $this->pending_place_key !== '';
    }

    private function hasPlace(): bool
    {
        return $this->hasPendingPlace() || ($this->location_id !== null && $this->location_id !== '');
    }

    /**
     * Fail the save because the chosen place can no longer be resolved: the
     * pending fields are dropped, the message lands on the picker's spot, and
     * the picker is asked to start over. Nothing has been written — the
     * intake throws before anything else happens.
     *
     * The picker is a child of this form, and a plain dispatch bubbles up the
     * component tree only — never to descendants. The reset is therefore
     * addressed to the picker by name.
     */
    private function refusePlace(): never
    {
        $this->location_id = null;
        $this->clearPendingPlace();

        $this->dispatch('place-selection-expired')->to(VenuePicker::class);
        $this->showPlacePicker();

        throw ValidationException::withMessages([
            'location_id' => __('location.error_place_no_longer_available'),
        ]);
    }

    private function clearPendingPlace(): void
    {
        $this->pending_place_key = null;
        $this->pending_place_name = null;
        $this->pending_place_address = null;
    }

    private static function textOrNull(string $value): ?string
    {
        return $value !== '' ? $value : null;
    }
}
