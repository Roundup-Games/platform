<?php

namespace App\Livewire\Events;

use App\Enums\ContentLanguage;
use App\Enums\EventType;
use App\Livewire\Concerns\BindsEventPlace;
use App\Models\Event;
use App\Rules\PhoneNumberRule;
use App\Traits\BuildsTranslatableFormFields;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class CreateEvent extends Component
{
    use BindsEventPlace;
    use BuildsTranslatableFormFields;

    public int $step = 1;

    public ?string $confirmingAction = null;

    public const MAX_STEPS = 4;

    public string $name = '';

    public string $short_description = '';

    public string $description = '';

    public string $type = 'game_day';

    public string $start_date = '';

    public string $end_date = '';

    public string $language = 'en';

    public string $venue_name = '';

    public string $venue_address = '';

    public string $city = '';

    public string $country = '';

    public string $postal_code = '';

    public ?int $max_participants = null;

    /** Fee in euros (e.g. "12.50") as typed by the organizer; stored as integer cents. */
    public ?string $individual_registration_fee = '';

    /** Early-bird discount in euros; stored as integer cents. */
    public ?string $early_bird_discount = '';

    public string $early_bird_deadline = '';

    public string $registration_opens_at = '';

    public string $registration_closes_at = '';

    public string $rules = '';

    public string $schedule = '';

    public string $contact_email = '';

    public string $contact_phone = '';

    public bool $is_public = true;

    public function mount(): void
    {
        $this->authorize('create', Event::class);
        // Community wall-calendar prefill (R089): the date pickers show
        // Berlin calendar dates so "two weeks out" means the same day
        // everywhere.
        $this->start_date = community_now()->addDays(14)->format('Y-m-d');
        $this->end_date = community_now()->addDays(16)->format('Y-m-d');

        // Initialize active locale to baseline
        if ($this->activeLocale === '') {
            $this->activeLocale = $this->language;
        }
    }

    /**
     * @return array<int, string>
     */
    public function getTranslatableFields(): array
    {
        return ['name', 'description', 'short_description'];
    }

    public function nextStep(): void
    {
        $this->validateStep($this->step);
        if ($this->step < self::MAX_STEPS) {
            $this->step++;
        }
    }

    public function previousStep(): void
    {
        if ($this->step > 1) {
            $this->step--;
        }
    }

    public function goToStep(int $step): void
    {
        if ($step < $this->step) {
            $this->step = $step;
        } elseif ($step > $this->step) {
            for ($s = $this->step; $s < $step; $s++) {
                $this->validateStep($s);
            }
            $this->step = $step;
        }
    }

    public function create(): void
    {
        $this->validateStep($this->step);
        $this->authorize('create', Event::class);

        $parsedRules = $this->rules !== '' ? array_filter(array_map('trim', explode("\n", $this->rules)), fn (string $line): bool => $line !== '') : null;
        $parsedSchedule = $this->schedule !== '' ? array_filter(array_map('trim', explode("\n", $this->schedule)), fn (string $line): bool => $line !== '') : null;

        $translatable = $this->buildTranslatableValues(
            ['name', 'description', 'short_description'],
            $this->language,
            ['name' => $this->name, 'description' => $this->description, 'short_description' => $this->short_description],
        );

        // Input edge (R089): registration/early-bird datetimes are the
        // organizer's wall clock — persist true UTC instants ('' maps to
        // null via wall_time_to_utc). start_date and end_date are date-only
        // picks (no wall-time instant) and pass through.
        $earlyBirdDeadline = wall_time_to_utc($this->early_bird_deadline)?->format('Y-m-d H:i:s');
        $registrationOpensAt = wall_time_to_utc($this->registration_opens_at)?->format('Y-m-d H:i:s');
        $registrationClosesAt = wall_time_to_utc($this->registration_closes_at)?->format('Y-m-d H:i:s');

        // The chosen place is resolved here and only here, in the event's
        // transaction: a place that does not exist yet becomes a row when
        // the event is saved, and only then (M086/S06-T03). The free-text
        // venue columns follow the place; with no place they are the typed
        // text, the display fallback.
        $event = DB::transaction(function () use ($translatable, $earlyBirdDeadline, $registrationOpensAt, $registrationClosesAt, $parsedRules, $parsedSchedule): Event {
            $place = $this->resolvePlace();

            return Event::create(array_filter([
                'name' => $translatable['name'],
                'short_description' => $translatable['short_description'],
                'description' => $translatable['description'],
                'type' => $this->type,
                'status' => 'draft',
                'language' => $this->language,
                'start_date' => $this->start_date,
                'end_date' => $this->end_date,
                ...$this->venueColumnsForSave($place),
                'location_id' => $place?->getKey(),
                'max_participants' => $this->max_participants,
                'individual_registration_fee' => $this->eurToCents($this->individual_registration_fee) ?? 0,
                'early_bird_discount' => $this->eurToCents($this->early_bird_discount),
                'early_bird_deadline' => $earlyBirdDeadline,
                'registration_opens_at' => $registrationOpensAt,
                'registration_closes_at' => $registrationClosesAt,
                'rules' => $parsedRules,
                'schedule' => $parsedSchedule,
                'contact_email' => $this->contact_email !== '' ? $this->contact_email : null,
                'contact_phone' => $this->contact_phone !== '' ? $this->contact_phone : null,
                'organizer_id' => Auth::id(),
                'is_public' => $this->is_public,
            ], fn ($value) => $value !== null));
        });

        Log::info('Event created', [
            'event_id' => $event->id,
            'event_slug' => $event->slug,
            'name' => $event->name,
            'type' => $event->type?->value,
            'organizer_id' => Auth::id(),
            'location_id' => $event->location_id,
        ]);

        session()->flash('success', __('events.flash_event_name_created_successfully', ['name' => $event->name]));
        $this->redirect(route('events.manage', ['slug' => $event->slug]), navigate: true);
    }

    /**
     * Convert a euro amount as typed into the fee inputs ("12.50") into
     * integer cents for storage; an emptied field maps to null so the
     * NOT NULL fee column falls back to its 0 (free) default.
     */
    private function eurToCents(?string $eur): ?int
    {
        return filled($eur) ? (int) round(((float) $eur) * 100) : null;
    }

    /**
     * A place the organizer chose that can no longer be resolved fails the
     * save: back to the venue step, where the picker and its message sit.
     */
    protected function showPlacePicker(): void
    {
        $this->step = 2;
    }

    private function validateStep(int $step): void
    {
        $rules = match ($step) {
            1 => array_merge(
                [
                    'name' => 'required|string|max:255',
                    'short_description' => 'nullable|string|max:500',
                    'description' => 'nullable|string',
                    'type' => 'required|in:'.implode(',', EventType::values()),
                    // Wall-calendar gate (R089): "after today" means after
                    // the community calendar's today (Europe/Berlin).
                    'start_date' => 'required|date|after:'.community_now()->toDateString(),
                    'end_date' => 'required|date|after_or_equal:start_date',
                    'language' => 'required|in:'.implode(',', ContentLanguage::values()),
                ],
                $this->translatableValidationRules(
                    ['name' => 'required|string|max:255', 'short_description' => 'nullable|string|max:500', 'description' => 'nullable|string'],
                    $this->language,
                ),
            ),
            // The picker's fields are validated with the rest of the venue step;
            // their content is judged again at save by resolvePlace().
            2 => array_merge([
                'venue_name' => 'nullable|string|max:255',
                'venue_address' => 'nullable|string',
                'city' => 'nullable|string|max:255',
                'country' => 'nullable|string|max:3',
                'postal_code' => 'nullable|string|max:20',
            ], $this->placeRules()),
            3 => [
                'max_participants' => 'nullable|integer|min:1',
                'individual_registration_fee' => 'nullable|numeric|min:0',
                'early_bird_discount' => 'nullable|numeric|min:0',
                'early_bird_deadline' => 'nullable|date',
                'registration_opens_at' => 'nullable|date',
                'registration_closes_at' => 'nullable|date|after:registration_opens_at',
            ],
            4 => [
                'rules' => 'nullable|string',
                'schedule' => 'nullable|string',
                'contact_email' => 'nullable|email',
                'contact_phone' => ['nullable', 'string', new PhoneNumberRule],
                'is_public' => 'boolean',
            ],

            default => null,
        };

        if ($rules !== null) {
            $this->validate($rules);
        }
    }

    public function render(): View
    {
        return view('livewire.events.create-event');
    }
}
