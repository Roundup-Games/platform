<?php

use App\Enums\ActivityType;
use App\Enums\CampaignStatus;
use App\Enums\GameType;
use App\Enums\ParticipantStatus;
use App\Enums\VenueType;
use App\Enums\Visibility;
use App\Livewire\Campaigns\CampaignDetail;
use App\Livewire\Campaigns\EditCampaign;
use App\Models\ActivityLog;
use App\Models\Campaign;
use App\Models\CampaignParticipant;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use App\Services\VenueIntakeService;
use App\Support\Edit\FieldTiers;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Config;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\Conversions\Jobs\PerformConversionsJob;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Traits\CapturesLogRecords;

//
// Guards the owner edit mode on the campaign detail page (M084/S03-T03, D317 + D314).
//
// The lock is always the production predicate: an Approved non-owner participant
// row (HasAgreementLock). Nothing here stubs isAgreementLocked().
//

uses(CapturesLogRecords::class);

beforeEach(function () {
    Notification::fake();
});

// ── Helpers ──────────────────────────────────────────────

function editCampaignModeOwner(array $overrides = []): User
{
    return User::factory()->create(array_merge(['timezone' => 'Europe/Berlin', 'profile_complete' => true], $overrides));
}

/**
 * A weekly TTRPG campaign with every inventory field set to a known value.
 *
 * @param  array<string, mixed>  $overrides
 */
function editCampaignModeCampaign(User $owner, array $overrides = []): Campaign
{
    return Campaign::factory()->create(array_merge([
        'owner_id' => $owner->id,
        'name' => ['en' => 'Shadows of Waterdeep', 'de' => 'Schatten von Tiefwasser'],
        'description' => ['en' => 'A weekly intrigue campaign.', 'de' => 'Ein wöchentliches Intrigen-Abenteuer.'],
        'game_type' => 'ttrpg',
        'status' => CampaignStatus::Active->value,
        'recurrence' => 'weekly',
        'time_of_day' => '19:00',
        'session_duration' => 3,
        'price_per_session' => 12.5,
        'min_players' => 2,
        'max_players' => 5,
        'bench_mode' => false,
        'language' => 'en',
        'visibility' => Visibility::Protected->value,
        'experience_level' => 'beginner',
        'complexity' => 2.25,
        'vibe_flags' => ['cooperative'],
        'host_note' => 'Bring dice',
        'location_instructions' => 'Ring the bell',
        'safety_rules' => ['tools' => ['x-card'], 'lines_and_veils_text' => 'No spiders', 'custom_note' => ''],
    ], $overrides));
}

/** ONE confirmed non-owner: the campaign is agreement-locked from here on. */
function editCampaignModeLock(Campaign $campaign): CampaignParticipant
{
    return CampaignParticipant::factory()->create([
        'campaign_id' => $campaign->id,
        'user_id' => User::factory()->create()->id,
        'status' => ParticipantStatus::Approved->value,
    ]);
}

/** Whether the rendered HTML shows the input or select with the given id as disabled. */
function editCampaignModeFieldDisabled(string $html, string $id): bool
{
    return (bool) preg_match('/<(?:input|select)[^>]*\bid="'.preg_quote($id, '/').'"[^>]*\bdisabled/', $html);
}

/**
 * The opening tag of the input or select carrying the given id — null when the
 * form does not render that field. Lets a case pin the wire:model of one field
 * without depending on the attribute order the view happens to use.
 *
 * The twin of editGameModeFieldTag() in EditGameModeTest.php.
 */
function editCampaignModeFieldTag(string $html, string $id): ?string
{
    return preg_match('/<(?:input|select)\b[^>]*\bid="'.preg_quote($id, '/').'"[^>]*>/', $html, $tag) === 1 ? $tag[0] : null;
}

function editCampaignModeMounted(Campaign $campaign, ?User $as = null)
{
    return Livewire::actingAs($as ?? $campaign->owner)
        ->test(EditCampaign::class, ['campaign' => $campaign]);
}

/**
 * Swap the public disk — the media library's disk — for one whose writes fail
 * the way a full or unreachable storage fails: every write throws
 * UnableToWriteFile. Reads are untouched, and the Livewire temporary upload
 * lives on another disk.
 *
 * The twin of editGameModeUnwritablePublicDisk() in EditGameModeTest.php —
 * copied under its own name because both files declare global helpers.
 */
function editCampaignModeUnwritablePublicDisk(): void
{
    Storage::fake('public');
    $fake = Storage::disk('public');

    $adapter = new class($fake->path('')) extends LocalFilesystemAdapter
    {
        public function writeStream(string $path, $contents, Config $config): void
        {
            throw UnableToWriteFile::atLocation($path, 'public disk is unwritable in this test');
        }
    };

    Storage::set('public', new FilesystemAdapter(new Flysystem($adapter), $adapter, $fake->getConfig()));
}

/**
 * Turn the cover picked on a mounted edit form into what a Livewire temporary
 * upload is in the browser: a file whose metadata is GONE once it is stored.
 *
 * ->set('cover_image', <file>) drives the real upload round trip
 * (_startUpload → validateAndStore → _finishUpload), so the form holds a real
 * TemporaryUploadedFile on the temporary disk. The test harness stores a
 * `<hash>.json` sidecar next to it, and TemporaryUploadedFile::getSize() and
 * ::getMimeType() answer from that sidecar only under runningUnitTests() — the
 * branch that hides the production failure this guards. The helper strips
 * `size` and `type` from the sidecar (the name stays: spatie derives the
 * stored file name from it), so both reads take their production branch and
 * read the temporary file itself.
 *
 * Storing the upload then behaves exactly as in production: spatie copies the
 * file into the media collection and unlinks the temporary file, so every read
 * of the upload AFTER it was stored fails with
 * League\Flysystem\UnableToRetrieveMetadata.
 *
 * The twin of editGameModeConsumableCover() in EditGameModeTest.php.
 */
function editCampaignModeConsumableCover(Testable $form): void
{
    $upload = $form->get('cover_image');

    if (! $upload instanceof TemporaryUploadedFile) {
        throw new RuntimeException('Pick a cover image on the edit form before making it consumable.');
    }

    $disk = FileUploadConfiguration::storage();
    $sidecar = FileUploadConfiguration::path($upload->getFilename().'.json');
    $meta = json_decode((string) $disk->get($sidecar), true);

    if (! is_array($meta) || ! isset($meta['size'], $meta['type'])) {
        throw new RuntimeException('The metadata sidecar of the picked upload was not found: the Livewire upload harness changed.');
    }

    $disk->put($sidecar, json_encode(Arr::except($meta, ['size', 'type'])));
}

/**
 * The src of the hero <img> of a rendered detail page — null when the page
 * renders no hero image. The detail page carries exactly one such backdrop
 * (the blurred, aria-hidden hero), so the src read here is the hero's.
 *
 * The twin of editGameModeHeroImageSrc() in EditGameModeTest.php.
 */
function editCampaignModeHeroImageSrc(string $html): ?string
{
    return preg_match('/<img src="([^"]*)"[^>]*aria-hidden="true" fetchpriority="high">/', $html, $src) === 1
        ? html_entity_decode($src[1], ENT_QUOTES)
        : null;
}

/**
 * Save a cover through the edit form with the conversion job left PENDING —
 * the async shape of production — and return the stored media together with
 * the parent detail page, already back in its read-only state the way the
 * browser puts it right after the save (startEditing → campaign-edit-saved).
 *
 * Call Queue::fake() and Storage::fake('public') first: with the test suite's
 * sync queue the conversion would be generated inside the save request.
 *
 * The twin of editGameModeCoverSavedWithPendingConversion() in EditGameModeTest.php.
 *
 * @return array{0: Media, 1: Testable}
 */
function editCampaignModeCoverSavedWithPendingConversion(bool $locked): array
{
    $owner = editCampaignModeOwner();
    $campaign = editCampaignModeCampaign($owner);

    if ($locked) {
        editCampaignModeLock($campaign);
    }

    $form = editCampaignModeMounted($campaign)
        ->set('cover_image', UploadedFile::fake()->image('cover.jpg', 800, 600));

    editCampaignModeConsumableCover($form);

    $form->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('campaign-edit-saved');

    $media = $campaign->fresh()->getFirstMedia('cover');

    if (! $media instanceof Media) {
        throw new RuntimeException('The cover was not stored.');
    }

    return [
        $media,
        Livewire::actingAs($owner)
            ->test(CampaignDetail::class, ['id' => $campaign->id])
            ->call('startEditing')
            ->fireEvent('campaign-edit-saved')
            ->assertSet('editing', false),
    ];
}

/**
 * The changed_fields of every CampaignUpdated activity entry for the campaign, oldest first.
 *
 * @return list<list<string>>
 */
function editCampaignModeChangedFields(Campaign $campaign): array
{
    return ActivityLog::query()
        ->where('subject_type', $campaign->getMorphClass())
        ->where('subject_id', $campaign->getKey())
        ->where('event_type', ActivityType::CampaignUpdated->value)
        ->orderBy('created_at')
        ->get()
        ->map(function (ActivityLog $log): array {
            $properties = is_string($log->properties) ? json_decode($log->properties, true) : $log->properties;

            return $properties['changed_fields'] ?? [];
        })
        ->all();
}

/**
 * The RAW JSON of the two translatable columns — the bytes the database
 * holds, not the locale-resolved text. Captured before an edit, it is what a
 * "keeps both translations" case compares the row against afterwards: a
 * translation re-labelled under another locale key shows up here even when
 * the text itself is unchanged.
 *
 * @return array{name: mixed, description: mixed}
 */
function editCampaignModeStoredTranslations(Campaign $campaign): array
{
    return [
        'name' => $campaign->fresh()->getRawOriginal('name'),
        'description' => $campaign->fresh()->getRawOriginal('description'),
    ];
}

// ═══════════════════════════════════════════════════════════
// (1) MOUNT — PRE-FILL
// ═══════════════════════════════════════════════════════════

describe('EditCampaign — mount', function () {
    it('pre-fills every editable property from the inventory', function () {
        $owner = editCampaignModeOwner();
        $venue = createVerifiedVenue();
        $campaign = editCampaignModeCampaign($owner, ['location_id' => $venue->id]);
        $systemId = $campaign->fresh()->gameSystems->first()->id;

        editCampaignModeMounted($campaign)
            ->assertOk()
            ->assertSet('game_type', 'ttrpg')
            ->assertSet('step', 'form')
            ->assertSet('name', 'Shadows of Waterdeep')
            ->assertSet('description', 'A weekly intrigue campaign.')
            ->assertSet('pendingTranslations.de.name', 'Schatten von Tiefwasser')
            ->assertSet('pendingTranslations.de.description', 'Ein wöchentliches Intrigen-Abenteuer.')
            ->assertSet('recurrence', 'weekly')
            ->assertSet('time_of_day', '19:00')
            ->assertSet('session_duration', '3')
            ->assertSet('price_per_session', '12.5')
            ->assertSet('min_players', 2)
            ->assertSet('max_players', 5)
            ->assertSet('bench_mode', false)
            ->assertSet('language', 'en')
            ->assertSet('visibility', Visibility::Protected->value)
            ->assertSet('location_id', $venue->id)
            ->assertSet('location_instructions', 'Ring the bell')
            ->assertSet('safety_rules', ['tools' => ['x-card'], 'lines_and_veils_text' => 'No spiders', 'custom_note' => ''])
            ->assertSet('experience_level', 'beginner')
            ->assertSet('complexity', '2.25')
            ->assertSet('host_note', 'Bring dice')
            ->assertSet('minimum_requirements', [])
            ->assertSet('vibePreferences', ['cooperative' => 'favorite'])
            ->assertSet('game_system_id', $systemId)
            ->assertSet('game_systems', [])
            ->assertSet('originalSystemIds', [$systemId])
            ->assertSet('cover_image', null)
            ->assertSet('isLocked', false)
            ->assertSet('lockedFields', []);
    });

    it('gives a user who cannot update the campaign a 403 on mount', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        $stranger = editCampaignModeOwner();

        editCampaignModeMounted($campaign, $stranger)
            ->assertForbidden();
    });
});

// ═══════════════════════════════════════════════════════════
// (2) UNLOCKED SAVE
// ═══════════════════════════════════════════════════════════

describe('EditCampaign — unlocked campaign', function () {
    it('saves a changed recurrence and time of day through AgreementEditService, and nothing else', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        editCampaignModeMounted($campaign)
            ->set('recurrence', 'bi-weekly')
            ->set('time_of_day', '20:30')
            ->call('save')
            ->assertHasNoErrors();

        expect($campaign->fresh()->recurrence)->toBe('bi-weekly')
            ->and($campaign->fresh()->time_of_day)->toBe('20:30');

        // An untouched form reports ONLY the two edited fields: every other
        // pre-filled value was a no-op for the service.
        expect(editCampaignModeChangedFields($campaign))->toBe([['recurrence', 'time_of_day']]);
    });

    // ── The game-system change is an edit like any other ──
    //
    // The system is the most material field (D313). On the campaign twin too
    // it goes through the same gate and transaction as the columns, and is
    // recorded beside them.
    //
    it('records a game-system change beside the columns it changed with', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        $newSystem = GameSystem::factory()->create();

        editCampaignModeMounted($campaign)
            ->set('game_system_id', $newSystem->id)
            ->set('host_note', 'Bring dice and snacks')
            ->call('save')
            ->assertHasNoErrors();

        expect($campaign->fresh()->gameSystems->pluck('id')->all())->toBe([$newSystem->id])
            ->and($campaign->fresh()->host_note)->toBe('Bring dice and snacks')
            ->and(editCampaignModeChangedFields($campaign))->toBe([['host_note', 'game_system_id']]);
    });

    // ── Unlimited capacity ──
    //
    // campaigns.max_players is nullable: the create form stores an emptied
    // field as NULL, and HasCapacity reads NULL as unlimited.
    //
    it('saves a cleared max_players as unlimited capacity instead of failing', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        editCampaignModeMounted($campaign)
            ->set('max_players', null)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('campaign-edit-saved');

        expect($campaign->fresh()->max_players)->toBeNull()
            ->and(editCampaignModeChangedFields($campaign))->toBe([['max_players']]);
    });
});

// ═══════════════════════════════════════════════════════════
// (3) + (4) LOCKED CAMPAIGN — READ-ONLY UI AND THE FORGED SAVE
// ═══════════════════════════════════════════════════════════

describe('EditCampaign — locked campaign', function () {
    it('renders the lock reason with the lock date and disables the Tier-1 inputs', function () {
        app()->setLocale('en');
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        $member = editCampaignModeLock($campaign);
        $lockDate = $member->fresh()->approved_at;

        $component = editCampaignModeMounted($campaign)
            ->assertSet('isLocked', true)
            ->assertSee(__('campaigns.content_agreement_locked', ['date' => format_date($lockDate, 'datetime')]));

        $html = $component->html();

        foreach (['campaign-recurrence', 'campaign-time', 'campaign-duration', 'campaign-price', 'campaign-min-players', 'campaign-language'] as $id) {
            expect(editCampaignModeFieldDisabled($html, $id))->toBeTrue("field [{$id}] should be disabled");
        }

        // The offered system (Tier 1) is read-only: its picker's search input is disabled.
        expect(editCampaignModeFieldDisabled($html, 'campaign-system-search'))->toBeTrue();

        // Still SHOWS the fields — a vanished field reads as a bug.
        expect($html)->toContain('id="campaign-time"')
            ->toContain('id="campaign-recurrence"')
            ->toContain('id="campaign-price"');

        // max_players is direction-dependent: an increase stays available.
        expect(editCampaignModeFieldDisabled($html, 'campaign-max-players'))->toBeFalse();

        // The lock map is exactly FieldTiers' Tier-1 set for the campaign.
        expect(array_keys($component->instance()->lockedFields()))->toBe([
            'game_systems', 'game_system_id', 'game_type', 'recurrence', 'time_of_day',
            'session_duration', 'price_per_session', 'min_players', 'bench_mode', 'language',
        ]);
    });

    it('classifies fields through FieldTiers and never a direction-dependent field as locked', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        /** @var EditCampaign $component */
        $component = editCampaignModeMounted($campaign)->instance();

        expect($component->tierOf('recurrence'))->toBe(FieldTiers::TIER_LOCKED)
            ->and($component->tierOf('time_of_day'))->toBe(FieldTiers::TIER_LOCKED)
            ->and($component->tierOf('name'))->toBe(FieldTiers::TIER_FREE)
            ->and($component->tierOf('location_id'))->toBe(FieldTiers::TIER_NOTIFIED)
            ->and($component->tierOf('max_players'))->toBe(FieldTiers::TIER_FREE)
            ->and($component->tierOf('visibility'))->toBe(FieldTiers::TIER_FREE);
    });

    it('refuses a forged save with a changed recurrence and changes nothing', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        editCampaignModeLock($campaign);
        $before = $campaign->fresh()->only(['name', 'recurrence', 'time_of_day', 'price_per_session', 'description']);

        editCampaignModeMounted($campaign)
            ->set('recurrence', 'monthly')
            ->set('time_of_day', '21:00')
            ->set('name', 'Not applied either')
            ->call('save')
            ->assertHasErrors(['edit']);

        expect($campaign->fresh()->only(['name', 'recurrence', 'time_of_day', 'price_per_session', 'description']))->toEqual($before)
            ->and(editCampaignModeChangedFields($campaign))->toBe([]);
    });

    it('refuses a forged game-system change with the lock exception and leaves the pivot alone', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        editCampaignModeLock($campaign);
        $current = $campaign->fresh()->gameSystems->pluck('id')->all();

        editCampaignModeMounted($campaign)
            ->set('game_system_id', GameSystem::factory()->create()->id)
            ->call('save')
            ->assertHasErrors(['edit']);

        expect($campaign->fresh()->gameSystems->pluck('id')->all())->toBe($current);
    });

    it('refuses to cap an unlimited campaign: capping takes capacity away', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, ['max_players' => null]);
        editCampaignModeLock($campaign);

        editCampaignModeMounted($campaign)
            ->set('max_players', 5)
            ->call('save')
            ->assertHasErrors(['edit' => fn ($rules, $messages) => $messages === [__('campaigns.error_agreement_locked')]])
            ->assertNotDispatched('campaign-edit-saved');

        expect($campaign->fresh()->max_players)->toBeNull()
            ->and(editCampaignModeChangedFields($campaign))->toBe([]);
    });

    it('removes the cap on a locked campaign: seats only open', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        editCampaignModeLock($campaign);

        editCampaignModeMounted($campaign)
            ->set('max_players', null)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('campaign-edit-saved');

        expect($campaign->fresh()->max_players)->toBeNull()
            ->and(editCampaignModeChangedFields($campaign))->toBe([['max_players']]);
    });
});

// ═══════════════════════════════════════════════════════════
// (5) + (9) FREE FIELDS ON A LOCKED CAMPAIGN
// ═══════════════════════════════════════════════════════════

describe('EditCampaign — locked campaign, free fields', function () {
    it('still saves name and description', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        editCampaignModeLock($campaign);

        editCampaignModeMounted($campaign)
            ->set('name', 'Shadows of Baldur’s Gate')
            ->set('description', 'Now with dragons.')
            ->call('save')
            ->assertHasNoErrors();

        expect($campaign->fresh()->getTranslation('name', 'en'))->toBe('Shadows of Baldur’s Gate')
            ->and($campaign->fresh()->getTranslation('description', 'en'))->toBe('Now with dragons.');
    });

    it('pre-fills the vibe flags and saves a changed set', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        editCampaignModeLock($campaign);

        editCampaignModeMounted($campaign)
            ->assertSet('vibePreferences', ['cooperative' => 'favorite'])
            ->set('vibePreferences', ['cooperative' => 'favorite', 'competitive' => 'favorite'])
            ->call('save')
            ->assertHasNoErrors();

        expect($campaign->fresh()->vibe_flags)->toBe(['cooperative', 'competitive'])
            ->and(editCampaignModeChangedFields($campaign))->toBe([['vibe_flags']]);
    });
});

// ═══════════════════════════════════════════════════════════
// COVER IMAGE — SAVED WITH THE FORM, FAILURES STAY VISIBLE (M084/S08-T01)
// ═══════════════════════════════════════════════════════════

describe('EditCampaign — cover image', function () {
    it('keeps the form open on the cover error when the upload fails during a full save, and still saves the columns', function () {
        editCampaignModeUnwritablePublicDisk();
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        editCampaignModeLock($campaign);

        $component = editCampaignModeMounted($campaign)
            ->set('name', 'Shadows of Baldur’s Gate')
            ->set('cover_image', UploadedFile::fake()->image('cover.jpg', 800, 600))
            ->call('save')
            ->assertHasErrors(['cover_image'])
            ->assertNotDispatched('campaign-edit-saved');

        // The columns went through the service; only the cover failed. The owner
        // keeps the form (and the picked upload) to retry or drop it — no
        // success flash closes the form over an error nobody would see.
        expect($campaign->fresh()->getTranslation('name', 'en'))->toBe('Shadows of Baldur’s Gate')
            ->and(editCampaignModeChangedFields($campaign))->toBe([['name']])
            ->and(session('success'))->toBeNull();

        // The retry succeeds once the disk is back.
        Storage::fake('public');

        $component->call('saveCover')->assertDispatched('campaign-edit-saved');

        expect($campaign->fresh()->getFirstMedia('cover'))->not->toBeNull();
    });

    it('uploads a cover through a full save and through saveCover() on an unlocked and on a locked campaign', function (bool $locked, string $action) {
        Storage::fake('public');
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        if ($locked) {
            editCampaignModeLock($campaign);
        }

        editCampaignModeMounted($campaign)
            ->set('cover_image', UploadedFile::fake()->image('cover.jpg', 800, 600))
            ->call($action)
            ->assertHasNoErrors()
            ->assertDispatched('campaign-edit-saved')
            ->assertSet('cover_image', null);

        expect($campaign->fresh()->getFirstMedia('cover'))->not->toBeNull()
            ->and($campaign->fresh()->name)->toBe('Shadows of Waterdeep');
    })->with([
        'unlocked campaign, full save' => [false, 'save'],
        'locked campaign, full save' => [true, 'save'],
        'unlocked campaign, saveCover()' => [false, 'saveCover'],
        'locked campaign, saveCover()' => [true, 'saveCover'],
    ]);

    //
    // In the browser a cover pick followed by Save answered HTTP 500 on every
    // run (S03 UAT, "Check 5 + 10"). The upload WAS stored — then storeCover()
    // logged the upload's mime type and size, and those reads hit the temporary
    // file spatie had just unlinked. The error left the form open with no message,
    // and the hero kept the old cover until a reload. A plain ->set('cover_image',
    // <file>) cannot see it: Livewire's test harness answers both reads from a
    // metadata sidecar instead of the file (editCampaignModeConsumableCover()).
    //
    it('does not read the uploaded file after it was stored', function (bool $locked, string $action) {
        Storage::fake('public');
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        if ($locked) {
            editCampaignModeLock($campaign);
        }

        $form = editCampaignModeMounted($campaign)
            ->set('cover_image', UploadedFile::fake()->image('cover.jpg', 800, 600));

        editCampaignModeConsumableCover($form);

        $form->call($action)
            ->assertHasNoErrors()
            ->assertDispatched('campaign-edit-saved')
            ->assertSet('cover_image', null);

        expect($campaign->fresh()->getFirstMedia('cover'))->not->toBeNull()
            ->and($campaign->fresh()->name)->toBe('Shadows of Waterdeep');
    })->with([
        'unlocked campaign, full save' => [false, 'save'],
        'locked campaign, full save' => [true, 'save'],
        'locked campaign, saveCover()' => [true, 'saveCover'],
    ]);
});

// ═══════════════════════════════════════════════════════════
// (7) VISIBILITY IS DIRECTION-DEPENDENT
// ═══════════════════════════════════════════════════════════

describe('EditCampaign — visibility on a locked campaign', function () {
    it('saves private → public and leaves every option enabled', function () {
        $owner = editCampaignModeOwner(['can_create_public_entries' => true]);
        $campaign = editCampaignModeCampaign($owner, ['visibility' => Visibility::Private->value]);
        editCampaignModeLock($campaign);

        editCampaignModeMounted($campaign)
            ->set('visibility', 'public')
            ->call('save')
            ->assertHasNoErrors();

        expect($campaign->fresh()->visibility)->toBe(Visibility::Public)
            ->and(editCampaignModeChangedFields($campaign))->toBe([['visibility']]);
    });

    it('refuses a switch to public from an owner who has neither the permission nor a verified venue', function () {
        // private → public is a Tier-3 change (D313), so the agreement gate never
        // stops it: this surface guard is the only thing that does.
        Notification::fake();
        $owner = editCampaignModeOwner(['can_create_public_entries' => false]);
        $campaign = editCampaignModeCampaign($owner, ['visibility' => Visibility::Private->value]);

        editCampaignModeMounted($campaign)
            ->set('name', 'Renamed campaign')
            ->set('visibility', Visibility::Public->value)
            ->call('save')
            ->assertHasErrors(['visibility'])
            ->assertNotDispatched('campaign-edit-saved');

        // Refused whole: the valid rename that rode along is not written either.
        expect($campaign->fresh()->visibility)->toBe(Visibility::Private)
            ->and($campaign->fresh()->getTranslation('name', 'en'))->toBe('Shadows of Waterdeep')
            ->and(editCampaignModeChangedFields($campaign))->toBe([]);
    });

    it('refuses public → private and disables only the private option', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, ['visibility' => Visibility::Public->value]);
        editCampaignModeLock($campaign);

        $component = editCampaignModeMounted($campaign);
        $html = $component->html();

        // Only the locked direction is disabled: the private option. The select
        // itself — and with it protected, and staying public — stays available.
        expect($html)->toContain('<option value="private" disabled>')
            ->and(editCampaignModeFieldDisabled($html, 'campaign-visibility'))->toBeFalse();

        $component
            ->set('visibility', 'private')
            ->call('save')
            ->assertHasErrors(['edit']);

        expect($campaign->fresh()->visibility)->toBe(Visibility::Public);
    });
});

// ═══════════════════════════════════════════════════════════
// (8) TRANSLATABLE PREFILL
// ═══════════════════════════════════════════════════════════

describe('EditCampaign — translatable fields', function () {
    it('pre-fills from the STORED translations and leaves both byte-identical on a save that changes only another field', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        editCampaignModeLock($campaign);

        editCampaignModeMounted($campaign)
            ->assertSet('activeLocale', 'en')
            ->assertSet('pendingTranslations.de.name', 'Schatten von Tiefwasser')
            ->call('switchLocale', 'de')
            ->assertSet('activeLocale', 'de')
            ->assertSet('pendingTranslations.de.name', 'Schatten von Tiefwasser')
            ->call('switchLocale', 'en')
            ->assertSet('name', 'Shadows of Waterdeep')
            ->set('host_note', 'Bring snacks too')
            ->call('save')
            ->assertHasNoErrors();

        expect($campaign->fresh()->getTranslations('name'))->toEqual(['en' => 'Shadows of Waterdeep', 'de' => 'Schatten von Tiefwasser'])
            ->and($campaign->fresh()->getTranslations('description'))->toEqual(['en' => 'A weekly intrigue campaign.', 'de' => 'Ein wöchentliches Intrigen-Abenteuer.'])
            ->and(editCampaignModeChangedFields($campaign))->toBe([['host_note']]);
    });
});

// ═══════════════════════════════════════════════════════════
// CONTENT-LANGUAGE CHANGE MOVES THE BASELINE (M084/S07, D324)
// ═══════════════════════════════════════════════════════════

//
// On an EDIT form a content-language change moves the baseline; it never
// re-labels text. Before this, `language` en → de left the English text in
// the fields while getBaselineLocale() already answered 'de', so the save
// stored {"de":"Shadows of Waterdeep","en":"Shadows of Waterdeep"} and
// destroyed the German translation. "Byte-identical" below is the RAW JSON of
// both columns, captured before the edit (editCampaignModeStoredTranslations()).
//

describe('EditCampaign — content-language change moves the baseline', function () {
    it('keeps both stored translations byte-identical when the content language changes en → de', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        $stored = editCampaignModeStoredTranslations($campaign);

        editCampaignModeMounted($campaign)
            ->assertSet('baselineFieldsLocale', 'en')
            ->set('language', 'de')
            ->assertSet('name', 'Schatten von Tiefwasser')
            ->assertSet('description', 'Ein wöchentliches Intrigen-Abenteuer.')
            ->assertSet('pendingTranslations.en.name', 'Shadows of Waterdeep')
            ->assertSet('pendingTranslations.en.description', 'A weekly intrigue campaign.')
            ->assertSet('activeLocale', 'de')
            ->assertSet('baselineFieldsLocale', 'de')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('campaign-edit-saved');

        expect($campaign->fresh()->language)->toBe('de')
            ->and(editCampaignModeStoredTranslations($campaign))->toBe($stored)
            ->and(editCampaignModeChangedFields($campaign))->toBe([['language']]);
    });

    it('keeps both byte-identical when the change and the save travel in ONE request', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        $stored = editCampaignModeStoredTranslations($campaign);

        // Livewire applies every property update first and runs the updated*
        // hooks before the method, so the baseline has moved when save() reads
        // the fields — also when `language` rides along in the save request.
        editCampaignModeMounted($campaign)
            ->update(calls: [['method' => 'save', 'params' => [], 'path' => '']], updates: ['language' => 'de'])
            ->assertHasNoErrors()
            ->assertDispatched('campaign-edit-saved');

        expect($campaign->fresh()->language)->toBe('de')
            ->and(editCampaignModeStoredTranslations($campaign))->toBe($stored)
            ->and(editCampaignModeChangedFields($campaign))->toBe([['language']]);
    });

    it('moves the baseline back de → en and keeps both byte-identical', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, ['language' => 'de']);
        $stored = editCampaignModeStoredTranslations($campaign);

        editCampaignModeMounted($campaign)
            ->assertSet('name', 'Schatten von Tiefwasser')
            ->set('language', 'en')
            ->assertSet('name', 'Shadows of Waterdeep')
            ->assertSet('description', 'A weekly intrigue campaign.')
            ->assertSet('pendingTranslations.de.name', 'Schatten von Tiefwasser')
            ->call('save')
            ->assertHasNoErrors();

        expect($campaign->fresh()->language)->toBe('en')
            ->and(editCampaignModeStoredTranslations($campaign))->toBe($stored)
            ->and(editCampaignModeChangedFields($campaign))->toBe([['language']]);
    });

    it('reports the content language next to only the fields the owner touched', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        $stored = editCampaignModeStoredTranslations($campaign);

        editCampaignModeMounted($campaign)
            ->set('recurrence', 'monthly')
            ->set('language', 'de')
            ->call('save')
            ->assertHasNoErrors();

        expect($campaign->fresh()->recurrence)->toBe('monthly')
            ->and($campaign->fresh()->language)->toBe('de')
            ->and(editCampaignModeStoredTranslations($campaign))->toBe($stored)
            ->and(editCampaignModeChangedFields($campaign))->toBe([['recurrence', 'language']]);
    });

    it('saves text edited after the change under the NEW locale', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        $stored = editCampaignModeStoredTranslations($campaign);

        editCampaignModeMounted($campaign)
            ->set('language', 'de')
            ->set('name', 'Neue Kampagne')
            ->call('save')
            ->assertHasNoErrors();

        expect($campaign->fresh()->getTranslations('name'))->toEqual(['en' => 'Shadows of Waterdeep', 'de' => 'Neue Kampagne'])
            ->and($campaign->fresh()->getRawOriginal('description'))->toBe($stored['description'])
            ->and(editCampaignModeChangedFields($campaign))->toBe([['name', 'language']]);
    });

    it('moves the baseline STRICTLY: an English-only campaign switched to German shows empty fields, keeps its English, and is refused until the German name is typed', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, [
            'name' => ['en' => 'Shadows of Waterdeep'],
            'description' => ['en' => 'A weekly intrigue campaign.'],
        ]);
        $stored = editCampaignModeStoredTranslations($campaign);

        // Nothing is copied across locale keys: the German fields are EMPTY
        // because the campaign has no German — the English stays where it was.
        $component = editCampaignModeMounted($campaign)
            ->set('language', 'de')
            ->assertSet('name', '')
            ->assertSet('description', '')
            ->assertSet('pendingTranslations.en.name', 'Shadows of Waterdeep')
            ->assertSet('pendingTranslations.en.description', 'A weekly intrigue campaign.');

        // name is required: an empty German baseline never reaches the service.
        $component
            ->call('save')
            ->assertHasErrors(['name'])
            ->assertNotDispatched('campaign-edit-saved');

        expect($campaign->fresh()->language)->toBe('en')
            ->and(editCampaignModeStoredTranslations($campaign))->toBe($stored)
            ->and(editCampaignModeChangedFields($campaign))->toBe([]);

        $component
            ->set('name', 'Schatten von Tiefwasser')
            ->call('save')
            ->assertHasNoErrors();

        expect($campaign->fresh()->language)->toBe('de')
            ->and($campaign->fresh()->getTranslations('name'))->toEqual(['en' => 'Shadows of Waterdeep', 'de' => 'Schatten von Tiefwasser'])
            ->and($campaign->fresh()->getRawOriginal('description'))->toBe($stored['description'])
            ->and(editCampaignModeChangedFields($campaign))->toBe([['name', 'language']]);
    });

    it('restores the exact prior state on en → de → en and fabricates no translation', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, [
            'name' => ['en' => 'Shadows of Waterdeep'],
            'description' => ['en' => 'A weekly intrigue campaign.'],
        ]);
        $stored = editCampaignModeStoredTranslations($campaign);

        editCampaignModeMounted($campaign)
            ->set('language', 'de')
            ->assertSet('name', '')
            ->set('language', 'en')
            ->assertSet('name', 'Shadows of Waterdeep')
            ->assertSet('description', 'A weekly intrigue campaign.')
            ->assertSet('activeLocale', 'en')
            ->call('save')
            ->assertHasNoErrors();

        // No `de` key appears: the detour through the empty German baseline
        // left not a trace in either column.
        expect($campaign->fresh()->language)->toBe('en')
            ->and(editCampaignModeStoredTranslations($campaign))->toBe($stored)
            ->and(editCampaignModeChangedFields($campaign))->toBe([]);
    });

    it('refuses a forged language change on a LOCKED campaign and writes nothing', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        editCampaignModeLock($campaign);
        $stored = editCampaignModeStoredTranslations($campaign);

        // The select is disabled once the agreement is locked, but a request
        // can still send the property: the hook swaps the fields in memory
        // only, and language is Tier 1 — the gate stays with the service.
        editCampaignModeMounted($campaign)
            ->set('language', 'de')
            ->call('save')
            ->assertHasErrors(['edit'])
            ->assertNotDispatched('campaign-edit-saved');

        expect($campaign->fresh()->language)->toBe('en')
            ->and(editCampaignModeStoredTranslations($campaign))->toBe($stored)
            ->and(editCampaignModeChangedFields($campaign))->toBe([]);
    });

    it('binds the content-language select LIVE so the fields swap the moment it changes', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        // Deferred, the select's value would only travel with the NEXT request
        // — together with text typed into fields that still show the previous
        // locale. The create form keeps the deferred binding (pinned by
        // CreateCampaignFormRenderTest): its select re-labels the typed text.
        editCampaignModeMounted($campaign)->assertSeeHtml('wire:model.live="language"');
    });
});

// ═══════════════════════════════════════════════════════════
// AN UNTOUCHED SAVE OF A ONE-LANGUAGE CAMPAIGN WRITES NOTHING (M084/S08-T04, D326)
// ═══════════════════════════════════════════════════════════

//
// The campaign twin of the one-language block in EditGameModeTest.php. A
// campaign with text in ONE language, saved through the edit mode without a
// single touch, stored a duplicate of that text under the other locale and
// reported name and description in changed_fields — so approved participants
// were told they changed when they did not (D326). The edit mode prunes
// spatie's fallback copy from mount on (pruneUnstoredTranslations): an
// untouched save of a one-language campaign writes nothing and reports nothing.
// Notifications are faked for the whole file (beforeEach above).
//

describe('EditCampaign — one-language campaign (D326)', function () {
    it('writes nothing and reports nothing on an untouched save', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, [
            'name' => ['en' => 'Shadows of Waterdeep'],
            'description' => ['en' => 'A weekly intrigue campaign.'],
        ]);
        $member = editCampaignModeLock($campaign);
        $stored = editCampaignModeStoredTranslations($campaign);

        editCampaignModeMounted($campaign)
            ->assertSet('isLocked', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('campaign-edit-saved');

        // Writes nothing: no `de` key appears — the English text was not duplicated
        // under German.
        expect(editCampaignModeStoredTranslations($campaign))->toBe($stored)
            ->and(array_keys($campaign->fresh()->getTranslations('name')))->toBe(['en'])
            ->and(array_keys($campaign->fresh()->getTranslations('description')))->toBe(['en']);

        // Reports nothing: no CampaignUpdated entry, and not one participant is told
        // the name and description changed.
        expect(editCampaignModeChangedFields($campaign))->toBe([]);

        Notification::assertNothingSentTo($member->user);
    });

    it('reports only the field the owner touched', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, [
            'name' => ['en' => 'Shadows of Waterdeep'],
            'description' => ['en' => 'A weekly intrigue campaign.'],
        ]);
        $stored = editCampaignModeStoredTranslations($campaign);

        // Recurrence is Tier 1, so the agreement is open for this save.
        editCampaignModeMounted($campaign)
            ->assertSet('isLocked', false)
            ->set('recurrence', 'bi-weekly')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('campaign-edit-saved');

        // The one CampaignUpdated entry reports only the recurrence — never the name
        // and description the form re-submitted untouched.
        expect(editCampaignModeChangedFields($campaign))->toBe([['recurrence']])
            ->and(editCampaignModeStoredTranslations($campaign))->toBe($stored)
            ->and($campaign->fresh()->recurrence)->toBe('bi-weekly');
    });

    it('shows the German tab empty and stores German text the owner types', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, [
            'name' => ['en' => 'Shadows of Waterdeep'],
            'description' => ['en' => 'A weekly intrigue campaign.'],
        ]);
        $stored = editCampaignModeStoredTranslations($campaign);

        // The campaign has no German, so the German tab is EMPTY — it no longer opens
        // on a copy of the English text the owner never wrote.
        editCampaignModeMounted($campaign)
            ->assertSet('pendingTranslations.de.name', '')
            ->assertSet('pendingTranslations.de.description', '')
            ->call('switchLocale', 'de')
            ->assertSet('activeLocale', 'de')
            ->set('pendingTranslations.de.name', 'Schatten von Tiefwasser')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('campaign-edit-saved');

        // Exactly what the owner typed is stored: the German name, and no German
        // description (that field stayed empty on the tab).
        expect($campaign->fresh()->getTranslations('name'))->toEqual(['en' => 'Shadows of Waterdeep', 'de' => 'Schatten von Tiefwasser'])
            ->and($campaign->fresh()->getRawOriginal('description'))->toBe($stored['description'])
            ->and(editCampaignModeChangedFields($campaign))->toBe([['name']]);
    });

    it('writes nothing and reports nothing on an untouched save of a German-primary campaign', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, [
            'language' => 'de',
            'name' => ['de' => 'Schatten von Tiefwasser'],
            'description' => ['de' => 'Ein wöchentliches Intrigen-Abenteuer.'],
        ]);
        $member = editCampaignModeLock($campaign);
        $stored = editCampaignModeStoredTranslations($campaign);

        editCampaignModeMounted($campaign)
            ->assertSet('baselineFieldsLocale', 'de')
            ->assertSet('name', 'Schatten von Tiefwasser')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('campaign-edit-saved');

        // Reports nothing: not one participant is told the name and description
        // changed — they did not.
        Notification::assertNothingSentTo($member->user);

        // Writes nothing: no `en` key appears — the German text was not duplicated
        // under English — and no CampaignUpdated entry exists.
        expect(editCampaignModeStoredTranslations($campaign))->toBe($stored)
            ->and(editCampaignModeChangedFields($campaign))->toBe([]);
    });
});

// ═══════════════════════════════════════════════════════════
// (10) LIFECYCLE GUARD
// ═══════════════════════════════════════════════════════════

describe('EditCampaign — the create form’s type actions are inert', function () {
    // The type switcher is create-only and the edit mode renders none, but a
    // request can still call the actions the shared form trait declares.

    it('ignores selectType: the type and every field it would have re-defaulted stay as stored', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        editCampaignModeMounted($campaign)
            ->assertSet('game_type', 'ttrpg')
            ->call('selectType', 'gathering')
            ->assertSet('game_type', 'ttrpg')
            // The create form's gathering defaults would read 12 and 'all'.
            ->assertSet('max_players', 5)
            ->assertSet('experience_level', 'beginner');
    });

    it('ignores changeType: it empties nothing', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        editCampaignModeMounted($campaign)
            ->call('changeType', 'gathering')
            ->assertSet('game_type', 'ttrpg')
            ->assertSet('host_note', 'Bring dice')
            ->assertSet('vibePreferences', ['cooperative' => 'favorite'])
            ->assertSet('experience_level', 'beginner')
            ->assertSet('complexity', '2.25');
    });
});

describe('EditCampaign — lifecycle guard', function () {
    it('refuses save() on a campaign that became Completed and changes nothing', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        $component = editCampaignModeMounted($campaign);
        $campaign->fresh()->update(['status' => CampaignStatus::Completed->value]);

        $component
            ->set('name', 'Too late')
            ->call('save')
            ->assertHasErrors(['edit']);

        expect($campaign->fresh()->getTranslation('name', 'en'))->toBe('Shadows of Waterdeep')
            ->and(editCampaignModeChangedFields($campaign))->toBe([]);
    });
});

// ═══════════════════════════════════════════════════════════
// DESCRIPTORS FOR EVERY GAME TYPE (M084/S08-T03, D325)
// ═══════════════════════════════════════════════════════════

//
// The campaign twin of the game block: the shared _hosting partial showed
// experience level and complexity for TTRPG, complexity alone for a board game
// and neither for a gathering. Decision D325: both are visible, editable fields
// for EVERY game type, and nothing the form shows is silently dropped.
//

describe('EditCampaign — descriptors for every game type', function () {
    it('renders experience level and complexity for every game type, enabled on a locked campaign', function (GameType $type, bool $locked) {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, ['game_type' => $type->value]);

        if ($locked) {
            editCampaignModeLock($campaign);
        }

        $html = editCampaignModeMounted($campaign)
            ->assertSet('game_type', $type->value)
            ->html();

        foreach (['campaign-experience' => 'experience_level', 'campaign-complexity' => 'complexity'] as $id => $property) {
            $tag = editCampaignModeFieldTag($html, $id);

            // Rendered exactly once, and the element carrying the id is the one
            // bound to the property. (->not negates only the assertion that follows
            // it, so the negation is written as a statement of its own.)
            expect($tag)->not->toBeNull("field [{$id}] is not rendered for [{$type->value}]");

            expect($tag)->toContain('wire:model="'.$property.'"')
                ->and(substr_count($html, 'id="'.$id.'"'))->toBe(1)
                ->and(substr_count($html, 'wire:model="'.$property.'"'))->toBe(1)
                // Both are Tier 3: the agreement lock never disables a descriptor.
                ->and(editCampaignModeFieldDisabled($html, $id))->toBeFalse("field [{$id}] should stay enabled");
        }

        // The form is a real <form wire:submit> with a submit button, so the BROWSER validates
        // before Livewire sees anything. The autofill writes a two-decimal BGG weight
        // (2.37, 2.15 …): on a coarser step grid the input is invalid and the submit event
        // never fires — Save would do nothing but show a native tooltip (verified on the
        // game twin in a browser: step="0.25" + 2.37 → 0 submits). min/max mirror the rule
        // 'nullable|numeric|min:1|max:5'.
        expect(editCampaignModeFieldTag($html, 'campaign-complexity'))->toContain('step="0.01"')
            ->toContain('min="1"')
            ->toContain('max="5"');
    })->with([
        'board game' => [GameType::BoardGame, false],
        'locked board game' => [GameType::BoardGame, true],
        'ttrpg' => [GameType::Ttrpg, false],
        'locked ttrpg' => [GameType::Ttrpg, true],
        'gathering' => [GameType::Gathering, false],
        'locked gathering' => [GameType::Gathering, true],
    ]);

    it('saves experience level and complexity on a gathering campaign', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, [
            'game_type' => GameType::Gathering->value,
            'experience_level' => null,
            'complexity' => null,
        ]);

        editCampaignModeMounted($campaign)
            ->assertSet('game_type', 'gathering')
            ->assertSet('experience_level', null)
            ->assertSet('complexity', null)
            ->set('experience_level', 'intermediate')
            ->set('complexity', '2.5')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('campaign-edit-saved');

        // The gathering form shows both inputs, so the write path stores both —
        // and reports exactly those two columns.
        expect($campaign->fresh()->experience_level)->toBe('intermediate')
            ->and($campaign->fresh()->complexity)->toBe('2.50')
            ->and(editCampaignModeChangedFields($campaign))->toBe([['experience_level', 'complexity']]);
    });
});

// ═══════════════════════════════════════════════════════════
// DETAIL PAGE WIRING
// ═══════════════════════════════════════════════════════════

// ── A place chosen in the picker (M086/S05-T04) ──
//
// The full-page form writes location_id itself, so a place the host chose in
// the picker is resolved on save through BuildsSessionForm::resolvePendingPlaceId() —
// the same intake the create form and the inline modals use. No row exists
// before the form saves.

describe('EditCampaign — place chosen in the picker', function () {
    it('creates the chosen place only when the form saves', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        // The typed fallback: a key for an empty list, resolved on save without a geocoder.
        $key = app(VenueIntakeService::class)->storeCandidates([], $owner->getKey());
        $locations = Location::count();

        $form = editCampaignModeMounted($campaign)
            ->set('pending_place_key', $key)
            ->set('pending_place_name', 'My Spot')
            ->set('pending_place_address', '12 Side St');

        // The key alone is not a place: nothing exists before the save.
        expect(Location::count())->toBe($locations);

        $this->captureLogRecords();

        $form->call('save')->assertHasNoErrors();

        $place = Location::where('name', 'My Spot')->firstOrFail();

        expect(Location::count())->toBe($locations + 1)
            ->and($place->latitude)->toBeNull()
            ->and($place->address)->toBe('12 Side St')
            ->and($place->source)->toBe('venue')
            ->and($campaign->fresh()->location_id)->toBe($place->getKey())
            // The intake's "created" line follows the commit: it is out once the save has gone through.
            ->and($this->logRecord('venue_intake.created')['context']['location_id'])->toBe($place->getKey());
    });

    it('keeps a stored venue as the location and creates nothing', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        $venue = Location::factory()->create([
            'name' => 'Board Cafe',
            'city' => 'Berlin',
            'is_verified' => true,
            'venue_type' => VenueType::Cafe,
        ]);
        $locations = Location::count();

        editCampaignModeMounted($campaign)
            ->set('location_id', $venue->id)
            ->call('save')
            ->assertHasNoErrors();

        expect($campaign->fresh()->location_id)->toBe($venue->id)
            ->and(Location::count())->toBe($locations);
    });

    it('fails the save with the choose-again message when the key expired, and creates nothing', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        $key = app(VenueIntakeService::class)->storeCandidates([], $owner->getKey());
        $locations = Location::count();

        // Candidate lists live thirty minutes.
        $this->travel(31)->minutes();

        editCampaignModeMounted($campaign)
            ->set('pending_place_key', $key)
            ->set('pending_place_name', 'My Spot')
            ->call('save')
            ->assertHasErrors(['location_id'])
            ->assertSee(__('location.error_place_no_longer_available'))
            ->assertSet('pending_place_key', null);

        expect(Location::count())->toBe($locations)
            ->and($campaign->fresh()->location_id)->toBeNull();
    });

    it('takes a freshly chosen place back when the agreement lock refuses the edit, and keeps the key for a retry', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);
        editCampaignModeLock($campaign);
        $key = app(VenueIntakeService::class)->storeCandidates([], $owner->getKey());
        $locations = Location::count();
        $current = $campaign->fresh()->gameSystems->pluck('id')->all();

        $this->captureLogRecords();

        // The new place travels with a Tier-1 change the lock refuses.
        editCampaignModeMounted($campaign)
            ->set('pending_place_key', $key)
            ->set('pending_place_name', 'My Spot')
            ->set('game_system_id', GameSystem::factory()->create()->id)
            ->call('save')
            ->assertHasErrors(['edit'])
            ->assertNotDispatched('campaign-edit-saved')
            // Nothing survived the refusal: no row, and the key is still the host's to retry with.
            ->assertSet('pending_place_key', $key);

        expect(Location::count())->toBe($locations)
            ->and($campaign->fresh()->location_id)->toBeNull()
            ->and($campaign->fresh()->gameSystems->pluck('id')->all())->toBe($current)
            // …and nothing claims a row was: the intake's lines follow a commit that never came.
            ->and($this->logRecord('venue_intake.created'))->toBeNull()
            ->and($this->logRecord('venue_intake.fallback_no_coordinates'))->toBeNull();
    });
});

describe('CampaignDetail — edit mode', function () {
    it('shows the Edit campaign button to the owner of an active campaign and mounts the edit form in place', function () {
        Storage::fake('public');
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        Livewire::actingAs($owner)
            ->test(CampaignDetail::class, ['id' => $campaign->id])
            ->assertSet('editing', false)
            ->assertSet('canEditCampaign', true)
            ->assertSee(__('campaigns.action_edit_campaign'))
            ->assertDontSee(__('games.action_save_game_changes'))
            ->call('startEditing')
            ->assertSet('editing', true)
            ->assertSee(__('games.action_save_game_changes'))
            ->assertSeeHtml('wire:click="cancel"');
    });

    it('hides the Edit campaign button from a user who cannot update the campaign and refuses startEditing', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, ['visibility' => Visibility::Public->value]);
        $stranger = editCampaignModeOwner();

        Livewire::actingAs($stranger)
            ->test(CampaignDetail::class, ['id' => $campaign->id])
            ->assertSet('canEditCampaign', false)
            ->assertDontSee(__('campaigns.action_edit_campaign'))
            ->call('startEditing')
            ->assertSet('editing', false);
    });

    it('hides the Edit campaign button once the campaign is completed', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner, ['status' => CampaignStatus::Completed->value]);

        Livewire::actingAs($owner)
            ->test(CampaignDetail::class, ['id' => $campaign->id])
            ->assertSet('canEditCampaign', false)
            ->assertDontSee(__('campaigns.action_edit_campaign'));
    });

    it('returns to the read-only page on the edit form events', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        Livewire::actingAs($owner)
            ->test(CampaignDetail::class, ['id' => $campaign->id])
            ->call('startEditing')
            ->assertSet('editing', true)
            ->call('stopEditing')
            ->assertSet('editing', false)
            ->assertSet('editSavedMessage', __('campaigns.flash_campaign_updated'))
            ->call('startEditing')
            ->assertSet('editing', true)
            ->call('cancelEditing')
            ->assertSet('editing', false)
            ->assertSet('editSavedMessage', null);
    });

    it('carries no save confirmation on a fresh mount', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        Livewire::actingAs($owner)
            ->test(CampaignDetail::class, ['id' => $campaign->id])
            ->assertSet('editSavedMessage', null)
            ->assertDontSee(__('campaigns.flash_campaign_updated'));
    });

    it('shows the success message from its own state when the edit form announced a save', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        // fireEvent() is the browser relay: it calls __dispatch on the component, the
        // entry point the child's dispatch() reaches with a SECOND request. The message
        // must therefore live in this component's state — a session flash written by
        // the child is readable in that request only and gone by the next one.
        $component = Livewire::actingAs($owner)
            ->test(CampaignDetail::class, ['id' => $campaign->id])
            ->call('startEditing')
            ->fireEvent('campaign-edit-saved')
            ->assertSet('editing', false)
            ->assertSet('editSavedMessage', __('campaigns.flash_campaign_updated'))
            ->assertSee(__('campaigns.flash_campaign_updated'));

        // Exactly one banner in the rendered markup — the state one. html(true) is the
        // same snapshot-stripped view assertSee() reads, so the count sees banners only.
        expect(substr_count($component->html(true), e(__('campaigns.flash_campaign_updated'))))->toBe(1);
    });

    it('clears the save confirmation when the owner edits again and shows none after a cancel', function () {
        $owner = editCampaignModeOwner();
        $campaign = editCampaignModeCampaign($owner);

        Livewire::actingAs($owner)
            ->test(CampaignDetail::class, ['id' => $campaign->id])
            ->call('startEditing')
            ->fireEvent('campaign-edit-saved')
            ->assertSee(__('campaigns.flash_campaign_updated'))
            ->call('startEditing')
            ->assertSet('editing', true)
            ->assertSet('editSavedMessage', null)
            ->assertDontSee(__('campaigns.flash_campaign_updated'))
            ->fireEvent('campaign-edit-cancelled')
            ->assertSet('editing', false)
            ->assertSet('editSavedMessage', null)
            ->assertDontSee(__('campaigns.flash_campaign_updated'));
    });
});

// ═══════════════════════════════════════════════════════════
// COVER SAVE — THE HERO SHOWS THE NEW COVER WHILE THE CONVERSION JOB IS PENDING (M084/S08-T05)
// ═══════════════════════════════════════════════════════════

//
// The twin of the GameDetail — cover save block in EditGameModeTest.php. The
// campaign hero reads resolveCoverUrl('hero') too, and the 'hero' rendition is
// produced by a QUEUED job: on a non-sync queue it lands seconds after the
// save — after the campaign-edit-saved request has already re-rendered the
// page. While the conversion file did not exist, rung 1 dropped to the
// representative system cover or og-default.jpg (singleFile() had already
// deleted the previous cover) and logged a cover.media_file_missing warning
// on every render in the window; the new cover showed only after a reload.
//

describe('CampaignDetail — cover save', function () {
    it('shows the NEW cover in the first render after a cover save while the conversion job is still pending', function (bool $locked) {
        // The async shape of production: the conversion job is pushed and stays pending.
        Queue::fake();
        Storage::fake('public');
        $this->captureLogRecords();

        [$media, $parent] = editCampaignModeCoverSavedWithPendingConversion($locked);

        // The conversion was pushed, not run: the original is on disk, the hero rendition is not.
        Queue::assertPushed(PerformConversionsJob::class);

        expect(file_exists($media->getPath()))->toBeTrue()
            ->and(file_exists($media->getPath('hero')))->toBeFalse();

        // The hero is the cover the owner just picked — the stored original —
        // not the default asset or a system cover.
        expect(editCampaignModeHeroImageSrc($parent->html(true)))->toBe($media->getUrl());

        // A pending conversion is worker lag, not a takedown: nothing warns.
        expect($this->logRecord('cover.media_file_missing'))->toBeNull();
    })->with([
        'unlocked campaign' => [false],
        'locked campaign' => [true],
    ]);

    it('serves the hero rendition once the queued conversion job has run', function (bool $locked) {
        // Serialized and restored the way the job crosses a real queue.
        Queue::fake()->serializeAndRestore();
        Storage::fake('public');

        [$media, $parent] = editCampaignModeCoverSavedWithPendingConversion($locked);

        // A worker picks the pushed job up and performs the conversions.
        $job = Queue::pushed(PerformConversionsJob::class)->sole();

        $job->handle(app(FileManipulator::class));

        expect(file_exists($media->getPath('hero')))->toBeTrue();

        // The next render (a later request, a reload) serves the rendition.
        $parent->call('startEditing')->fireEvent('campaign-edit-saved')->assertSet('editing', false);

        expect(editCampaignModeHeroImageSrc($parent->html(true)))->toBe($media->getUrl('hero'));
    })->with([
        'unlocked campaign' => [false],
        'locked campaign' => [true],
    ]);
});
