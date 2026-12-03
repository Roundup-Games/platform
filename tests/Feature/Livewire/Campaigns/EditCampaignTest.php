<?php

use App\Enums\ActivityType;
use App\Enums\Visibility;
use App\Livewire\Campaigns\CampaignsPage;
use App\Models\ActivityLog;
use App\Models\Campaign;
use App\Models\CampaignParticipant;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\User;
use App\Notifications\EntityUpdated;
use App\Services\VenueIntakeService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->gameSystem = GameSystem::factory()->create();
});

function createOwnedCampaign(User $owner, GameSystem $system, array $overrides = []): Campaign
{
    return Campaign::create(array_merge([
        'owner_id' => $owner->id,
        'game_system_id' => $system->id,
        'name' => ['en' => 'Test Campaign'],
        'description' => ['en' => 'Original description'],
        'session_duration' => 3,
        'visibility' => 'public',
        'status' => 'active',
        'recurrence' => 'weekly',
        'time_of_day' => '19:00',
        'language' => 'en',
    ], $overrides));
}

describe('Edit Campaign Modal', function () {
    it('opens edit modal with campaign data', function () {
        $campaign = createOwnedCampaign($this->owner, $this->gameSystem);

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)

            ->call('editCampaign', $campaign->id)
            ->assertSet('editingCampaignId', $campaign->id)
            ->assertSet('edit_name', 'Test Campaign')
            ->assertSet('edit_description', 'Original description')
            ->assertSet('edit_session_duration', '3')
            ->assertSet('edit_visibility', 'public');
    });
});

describe('Save Campaign Edit', function () {
    it('updates campaign name', function () {
        $campaign = createOwnedCampaign($this->owner, $this->gameSystem);

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)

            ->call('editCampaign', $campaign->id)
            ->set('edit_name', 'Updated Campaign Name')
            ->call('saveCampaignEdit');

        expect($campaign->fresh()->name)->toBe('Updated Campaign Name');
    });

    it('logs activity on update', function () {
        $campaign = createOwnedCampaign($this->owner, $this->gameSystem);

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)

            ->call('editCampaign', $campaign->id)
            ->set('edit_name', 'Changed Name')
            ->call('saveCampaignEdit');

        $log = ActivityLog::where('subject_type', (new Campaign)->getMorphClass())
            ->where('subject_id', $campaign->id)
            ->where('event_type', ActivityType::CampaignUpdated)
            ->first();

        expect($log)->not->toBeNull();
        expect($log->properties['changed_fields'])->toContain('name');
    });

    it('sends notifications to approved participants', function () {
        $campaign = createOwnedCampaign($this->owner, $this->gameSystem);
        $participant = User::factory()->create();
        CampaignParticipant::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => $participant->id,
        ]);

        Notification::fake();

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)

            ->call('editCampaign', $campaign->id)
            ->set('edit_name', 'Changed Name')
            ->call('saveCampaignEdit');

        Notification::assertSentTo(
            $participant,
            EntityUpdated::class,
            fn (EntityUpdated $notification) => in_array('name', $notification->changedColumns, true)
        );
    });
});

// ── A place chosen in the modal goes through the same write path (M086/S05-T04) ──
//
// The intake contract itself is EditCampaignVenueTest's; what is pinned here
// is that a place the save created is recorded and announced like any other venue.

describe('Save Campaign Edit — a new place', function () {
    it('records and announces the venue change when the edit saved a new place', function () {
        // Protected on purpose: a public campaign would be downgraded in the same
        // save by an owner without can_create_public_entries, and blur the fields.
        $campaign = createOwnedCampaign($this->owner, $this->gameSystem, ['visibility' => 'protected']);
        $participant = User::factory()->create();
        CampaignParticipant::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => $participant->id,
        ]);

        Notification::fake();

        // The typed fallback: a key for an empty list, resolved on save without a geocoder.
        $key = app(VenueIntakeService::class)->storeCandidates([], $this->owner->getKey());
        $locations = Location::count();

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)
            ->call('editCampaign', $campaign->id)
            ->set('edit_candidate_key', $key)
            ->set('edit_location_name', 'My Spot')
            ->set('edit_location_address', '12 Side St')
            ->set('edit_location_instructions', 'Ring the bell')
            ->call('saveCampaignEdit')
            ->assertHasNoErrors()
            ->assertSet('editingCampaignId', null);

        $place = Location::where('name', 'My Spot')->firstOrFail();
        $log = ActivityLog::where('subject_type', (new Campaign)->getMorphClass())
            ->where('subject_id', $campaign->id)
            ->where('event_type', ActivityType::CampaignUpdated)
            ->first();

        expect(Location::count())->toBe($locations + 1)
            ->and($campaign->fresh()->location_id)->toBe($place->getKey())
            ->and($campaign->fresh()->location_instructions)->toBe('Ring the bell')
            ->and($log)->not->toBeNull()
            ->and($log->properties['changed_fields'])->toBe(['location_id', 'location_instructions']);

        Notification::assertSentTo(
            $participant,
            EntityUpdated::class,
            fn (EntityUpdated $notification) => $notification->changedColumns === ['location_id', 'location_instructions']
        );
    });
});

describe('agreement lock', function () {
    it('refuses a session-duration edit on an agreement-locked campaign and renders the lock reason in the edit modal', function () {
        $campaign = createOwnedCampaign($this->owner, $this->gameSystem);
        CampaignParticipant::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => User::factory()->create()->id,
        ]);
        expect($campaign->isAgreementLocked())->toBeTrue();

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)

            ->call('editCampaign', $campaign->id)
            ->set('edit_session_duration', '4')
            ->set('edit_name', 'Not applied either')
            ->call('saveCampaignEdit')
            ->assertHasErrors(['edit' => fn ($rules, $messages) => $messages === [__('campaigns.error_agreement_locked')]])
            ->assertSee(__('campaigns.error_agreement_locked'))
            // Rendered by the modal's own `edit` block — the reason, as an alert.
            ->assertSeeHtml('<p role="alert" class="mb-3 text-sm text-error">'.e(__('campaigns.error_agreement_locked')).'</p>')
            ->assertDontSee(__('campaigns.flash_campaign_updated'))
            // The modal stays open so the reason stays on screen.
            ->assertSet('editingCampaignId', $campaign->id);

        // Nothing was written — not the Tier-3 name either.
        expect((float) $campaign->fresh()->session_duration)->toBe(3.0)
            ->and($campaign->fresh()->name)->toBe('Test Campaign');
        // ... and nothing was logged as an update.
        expect(ActivityLog::where('subject_type', (new Campaign)->getMorphClass())
            ->where('subject_id', $campaign->id)
            ->where('event_type', ActivityType::CampaignUpdated)
            ->count())->toBe(0);
    });

    // ── The modal says the rule before the owner types ──
    //
    // D314: locked fields read as locked, with the reason and the date. A
    // control that looks editable and is then refused on save reads as a bug.
    //
    it('renders the duration read-only with the lock reason while the campaign is agreement-locked', function () {
        app()->setLocale('en');
        $campaign = createOwnedCampaign($this->owner, $this->gameSystem);
        $participant = CampaignParticipant::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => User::factory()->create()->id,
        ]);
        $lockDate = $participant->fresh()->approved_at;

        $html = Livewire::actingAs($this->owner)->test(CampaignsPage::class)
            ->call('editCampaign', $campaign->id)
            ->assertSee(__('campaigns.content_agreement_locked', ['date' => format_date($lockDate, 'datetime')]))
            ->html();

        // Duration is Tier 1: read-only, but still shown.
        expect(htmlFieldIsDisabled($html, 'edit-campaign-duration'))->toBeTrue()
            ->and($html)->toContain('id="edit-campaign-duration"');

        // Visibility is direction-dependent: of a public locked campaign only the private option is locked.
        expect(htmlSelectOptionIsDisabled($html, 'edit-campaign-visibility', 'private'))->toBeTrue()
            ->and(htmlSelectOptionIsDisabled($html, 'edit-campaign-visibility', 'protected'))->toBeFalse()
            ->and(htmlFieldIsDisabled($html, 'edit-campaign-visibility'))->toBeFalse();
    });

    it('keeps the private option available on a locked campaign that is not public', function () {
        app()->setLocale('en');
        $campaign = createOwnedCampaign($this->owner, $this->gameSystem, ['visibility' => 'protected']);
        CampaignParticipant::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => User::factory()->create()->id,
        ]);

        $html = Livewire::actingAs($this->owner)->test(CampaignsPage::class)
            ->call('editCampaign', $campaign->id)
            ->html();

        expect(htmlSelectOptionIsDisabled($html, 'edit-campaign-visibility', 'private'))->toBeFalse()
            ->and(htmlFieldIsDisabled($html, 'edit-campaign-duration'))->toBeTrue();
    });

    it('renders the duration editable and shows no lock reason while nobody has joined', function () {
        app()->setLocale('en');
        $campaign = createOwnedCampaign($this->owner, $this->gameSystem);

        $html = Livewire::actingAs($this->owner)->test(CampaignsPage::class)
            ->call('editCampaign', $campaign->id)
            ->html();

        // The lock notice wording is not pinned: only that none is rendered.
        $lockNoticePrefix = Str::before(__('campaigns.content_agreement_locked', ['date' => '|']), '|');

        expect(htmlFieldIsDisabled($html, 'edit-campaign-duration'))->toBeFalse()
            ->and($html)->not->toContain($lockNoticePrefix)
            ->and(htmlSelectOptionIsDisabled($html, 'edit-campaign-visibility', 'private'))->toBeFalse();
    });

    it('refuses a public → private visibility switch on an agreement-locked campaign', function () {
        $campaign = createOwnedCampaign($this->owner, $this->gameSystem, ['visibility' => 'public']);
        CampaignParticipant::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => User::factory()->create()->id,
        ]);

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)

            ->call('editCampaign', $campaign->id)
            ->set('edit_visibility', 'private')
            ->call('saveCampaignEdit')
            ->assertHasErrors(['edit'])
            ->assertSee(__('campaigns.error_agreement_locked'))
            ->assertDontSee(__('campaigns.flash_campaign_updated'));

        expect($campaign->fresh()->visibility)->toBe(Visibility::Public);
    });

    it('allows a private → public visibility switch on an agreement-locked campaign', function () {
        $owner = User::factory()->create(['can_create_public_entries' => true]);
        $campaign = createOwnedCampaign($owner, $this->gameSystem, ['visibility' => 'private']);
        CampaignParticipant::factory()->create([
            'campaign_id' => $campaign->id,
            'user_id' => User::factory()->create()->id,
        ]);

        Livewire::actingAs($owner)->test(CampaignsPage::class)

            ->call('editCampaign', $campaign->id)
            ->set('edit_visibility', 'public')
            ->call('saveCampaignEdit')
            ->assertHasNoErrors()
            ->assertDontSee(__('campaigns.error_agreement_locked'))
            ->assertSee(__('campaigns.flash_campaign_updated'));

        expect($campaign->fresh()->visibility)->toBe(Visibility::Public);
    });

    it('still applies a session-duration edit while nobody has joined', function () {
        $campaign = createOwnedCampaign($this->owner, $this->gameSystem);
        expect($campaign->isAgreementLocked())->toBeFalse();

        Livewire::actingAs($this->owner)->test(CampaignsPage::class)

            ->call('editCampaign', $campaign->id)
            ->set('edit_session_duration', '4')
            ->call('saveCampaignEdit')
            ->assertHasNoErrors()
            ->assertDontSee(__('campaigns.error_agreement_locked'))
            ->assertSee(__('campaigns.flash_campaign_updated'))
            ->assertSet('editingCampaignId', null);

        expect((float) $campaign->fresh()->session_duration)->toBe(4.0);
    });
});
