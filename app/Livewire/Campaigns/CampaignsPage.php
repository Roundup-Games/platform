<?php

namespace App\Livewire\Campaigns;

use App\Enums\CampaignStatus;
use App\Enums\NotificationCategory;
use App\Enums\ParticipantStatus;
use App\Enums\Visibility;
use App\Models\Campaign;
use App\Models\CampaignParticipant;
use App\Notifications\EntityCancelled;
use App\Notifications\EntityCompleted;
use App\Services\Edit\AgreementEditService;
use App\Services\MyCampaignsBoardService;
use App\Services\NotificationService;
use App\Services\ParticipantLifecycle;
use App\Services\Roster;
use App\Traits\EditsVenueLocation;
use App\Traits\HandlesInvitations;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use RalphJSmit\Laravel\SEO\Support\SEOData;

#[Layout('layouts.app')]
class CampaignsPage extends Component
{
    use EditsVenueLocation;
    use HandlesInvitations;
    use WithPagination;

    /** Grows by 15 each time the user clicks "load more" on the community feed. */
    public int $activityFeedLimit = 15;

    // ── Edit Campaign State ──────────────────────────────
    public ?string $editingCampaignId = null;

    public ?string $confirmingAction = null;

    public string $edit_name = '';

    public string $edit_description = '';

    public ?string $edit_session_duration = '';

    public string $edit_visibility = 'private';

    public ?string $edit_location_id = null;

    public string $edit_location_instructions = '';

    public string $edit_location_name = '';

    public string $edit_location_city = '';

    public string $edit_location_address = '';

    // ── Venue Search State (edit modal) ────────────────
    public string $edit_venue_query = '';

    /** @var array<int, mixed> */
    public array $edit_venue_results = [];

    public bool $edit_venue_searched = false;

    public string $edit_address_mode = 'venue';

    // ── Place intake state (edit modal, M086/S05-T04) ──
    // A place the host chose but the save has not resolved yet is a
    // server-held key and nothing else: no row exists until saveCampaignEdit().

    public string $edit_place_name = '';

    public string $edit_place_address = '';

    public string $edit_place_city = '';

    /** The server-held list the last place search produced; read back by index when the host chooses. */
    #[Locked]
    public ?string $edit_place_search_key = null;

    /** @var array<int, array{name: string, display_name: string}> the candidates as shown — text only, never the place data */
    public array $edit_place_candidates = [];

    public bool $edit_place_searched = false;

    /** The server-held key of a place that does not exist yet; resolved by the save, never by a search. */
    public ?string $edit_candidate_key = null;

    // ── Edit Campaign ──────────────────────────────────────

    public function editCampaign(string $id): void
    {
        $campaign = Campaign::findOrFail($id);
        $this->authorize('update', $campaign);

        $this->editingCampaignId = $campaign->id;
        $this->edit_name = $campaign->name;
        $this->edit_description = $campaign->description ?? '';
        $this->edit_session_duration = $campaign->session_duration > 0 ? (string) $campaign->session_duration : '';
        $this->edit_visibility = $campaign->visibility->value ?? 'private';
        $this->edit_location_instructions = $campaign->location_instructions ?? '';
        $this->editShowLocation($campaign->location_id, $campaign->linkedLocation);
    }

    public function cancelEdit(): void
    {
        $this->reset([
            'editingCampaignId', 'edit_name', 'edit_description', 'edit_session_duration', 'edit_visibility',
            'edit_location_id', 'edit_location_instructions',
            'edit_location_name', 'edit_location_city', 'edit_location_address',
            'edit_venue_query', 'edit_venue_results', 'edit_venue_searched',
            'edit_address_mode', 'edit_candidate_key',
            'edit_place_name', 'edit_place_address', 'edit_place_city',
            'edit_place_search_key', 'edit_place_candidates', 'edit_place_searched',
        ]);
    }

    // Venue search/address actions provided by EditsVenueLocation trait

    /**
     * Save the inline edit modal. Validation, the public-visibility gate and
     * the no-op filter run here; the write itself goes through
     * {@see AgreementEditService::apply()} — the one place that decides what a
     * change is worth to the participants (D313) and whether the agreement lock
     * refuses it (D314). This method carries no tier logic of its own.
     *
     * @throws ValidationException From $this->validate(), or from the edit service when a Tier-1 change (here: session_duration, or public → private) hits an agreement-locked campaign — under the `edit` key the modal renders.
     */
    public function saveCampaignEdit(): void
    {
        if ($this->editingCampaignId === null) {
            return;
        }

        $campaign = Campaign::findOrFail($this->editingCampaignId);
        $this->authorize('update', $campaign);

        $this->validate([
            'edit_name' => 'required|string|max:255',
            'edit_description' => 'nullable|string|max:5000',
            'edit_session_duration' => 'nullable|numeric|min:0.5|max:24',
            'edit_visibility' => Visibility::validationRule(),
            'edit_location_id' => 'nullable|uuid|exists:locations,id',
            'edit_location_instructions' => 'nullable|string|max:1000',
            // A place chosen in the modal travels as its server-held key (and the
            // typed fallbacks). The key's content is the intake's to judge: an
            // unknown, expired or foreign key fails below with the choose-again
            // message, never a format error.
            'edit_candidate_key' => 'nullable|string|max:64',
            'edit_location_name' => 'nullable|string|max:255',
            'edit_location_address' => 'nullable|string|max:255',
        ]);

        // Gate public visibility
        if ($this->edit_visibility === 'public' && ! authenticatedUser()->can_create_public_entries) {
            $this->edit_visibility = 'protected';
        }

        // Machine column names are the single source of truth: the activity
        // log and EntityUpdated both consume them, and the notification
        // resolves human labels per RECIPIENT locale (ChangedFieldLabels).
        $changes = [];

        if ($campaign->name !== $this->edit_name) {
            $changes['name'] = $this->edit_name;
        }
        if (($campaign->description ?? '') !== $this->edit_description) {
            $changes['description'] = $this->edit_description !== '' ? $this->edit_description : null;
        }
        $newDuration = $this->edit_session_duration !== '' ? (float) $this->edit_session_duration : null;
        if ((float) ($campaign->session_duration ?? 0) !== (float) ($newDuration ?? 0)) {
            $changes['session_duration'] = $newDuration ?? 2;
        }
        if ($campaign->visibility?->value !== $this->edit_visibility) {
            $changes['visibility'] = $this->edit_visibility;
        }

        // The venue is settled inside the save's transaction, because a place
        // chosen in the modal becomes a row here and only here: when the edit is
        // actually saved (never on a search, never on a cancel), and under the
        // same transaction as the write — an edit the agreement lock refuses
        // below takes the new row back with it.
        $applied = DB::transaction(function () use ($campaign, $changes): bool {
            $locationId = $this->resolvedEditLocationId();

            if ($campaign->location_id !== $locationId) {
                $changes['location_id'] = $locationId;
            }
            if (($campaign->location_instructions ?? '') !== $this->edit_location_instructions) {
                $changes['location_instructions'] = $this->edit_location_instructions !== '' ? $this->edit_location_instructions : null;
            }

            if ($changes === []) {
                return false;
            }

            // The ONE write path for owner field changes. It is deliberately NOT
            // wrapped in a try/catch: when a Tier-1 change hits an agreement-locked
            // campaign it throws a ValidationException that Livewire places in the
            // error bag — the modal stays open and renders the reason, and nothing
            // below runs, so a refused edit never flashes a success.
            app(AgreementEditService::class)->apply($campaign, $changes, authenticatedUser());

            return true;
        });

        $this->cancelEdit();

        if ($applied) {
            session()->flash('success', __('campaigns.flash_campaign_updated'));
        }
    }

    /** Reveal 15 more community-feed items (load-more, not numbered pages). */
    public function loadMoreActivity(): void
    {
        $this->activityFeedLimit += 15;
    }

    public function render(): View
    {
        seo(new SEOData(
            title: __('campaigns.heading_my_campaigns'),
            description: __('campaigns.seo_description_my_campaigns', ['brand' => is_string($b = config('company.display_name')) ? $b : '']),
            robots: 'noindex, nofollow',
        ));

        $user = authenticatedUser();

        // Prioritized board: needs-attention -> active hosting/playing -> ended.
        // See MyCampaignsBoardService for the bucketing contract.
        $board = app(MyCampaignsBoardService::class)->build($user, $this->activityFeedLimit);

        // The campaign in the edit modal, read on every render of an open modal
        // so its Tier-1 controls show as locked the moment the lock exists
        // (D314). Rendering only: the gate is AgreementEditService's.
        $editingCampaign = $this->editingCampaignId !== null ? Campaign::query()->find($this->editingCampaignId) : null;

        return view('livewire.campaigns.campaigns-page', [
            'needsAttention' => $board['needs_attention'],
            'activeHosting' => $board['active_hosting'],
            'activePlaying' => $board['active_playing'],
            'pendingInvitations' => $board['pending_invitations'],
            'recentEnded' => $board['recent_ended'],
            'archiveCampaigns' => $board['archive'],
            'activityFeed' => $board['activity_feed'],
            'hasAnyCampaigns' => $board['has_any_campaigns'],
            'editingCampaignLockedAt' => $editingCampaign?->agreementLockedAt(),
            'editingCampaignIsPublic' => $editingCampaign?->visibility === Visibility::Public,
        ]);
    }

    public function leaveCampaign(string $campaignId): void
    {
        $user = authenticatedUser();
        $campaign = Campaign::findOrFail($campaignId);

        // Owner cannot leave their own campaign
        if ($campaign->owner_id === $user->id) {
            session()->flash('error', __('campaigns.error_cannot_leave_own_campaign'));

            return;
        }

        $participant = $campaign->participants()
            ->whereBelongsTo($user)
            ->whereIn('status', [
                ParticipantStatus::Approved->value,
                ParticipantStatus::Waitlisted->value,
                ParticipantStatus::Benched->value,
                ParticipantStatus::Pending->value,
            ])
            ->first();

        if ($participant === null || ! $user->can('leave', $campaign)) {
            session()->flash('error', __('campaigns.error_not_a_participant'));

            return;
        }

        app(ParticipantLifecycle::class)->depart($participant, $user);

        session()->flash('success', __('campaigns.flash_you_left_the_campaign'));
    }

    public function cancelCampaign(string $id): void
    {
        $campaign = Campaign::findOrFail($id);
        $this->authorize('update', $campaign);

        if ($campaign->status !== CampaignStatus::Active) {
            session()->flash('error', __('campaigns.error_campaign_not_active'));

            return;
        }

        $previousStatus = $campaign->status;
        $campaign->status = CampaignStatus::Cancelled;
        $campaign->save();

        Log::info('Campaign canceled', [
            'entity_id' => $campaign->id,
            'owner_id' => $campaign->owner_id,
            'previous_status' => $previousStatus->value,
            'new_status' => 'cancelled',
        ]);

        // Reject every waitlisted and benched participant — the cancellation
        // cascade, owned by Roster so waitlist+bench ordering lives in one
        // place and the cancel flow cannot forget half of it.
        app(Roster::class)->onCancellation($campaign);

        // Notify all approved participants (excluding owner) that the campaign was cancelled
        try {
            $approvedParticipants = $campaign->participants()
                ->where('status', 'approved')
                ->where('user_id', '!=', $campaign->owner_id)
                ->with('user')
                ->get();

            foreach ($approvedParticipants as $participant) {
                if ($participant->user === null) {
                    continue;
                }
                app(NotificationService::class)->send(
                    $participant->user,
                    new EntityCancelled($campaign),
                    NotificationCategory::CampaignCancelled
                );
            }
        } catch (\Throwable $e) {
            Log::error('notification.campaign_cancelled_dispatch_failed', [
                'campaign_id' => $campaign->id,
                'error' => $e->getMessage(),
            ]);
        }

        session()->flash('success', __('campaigns.flash_campaign_canceled'));
    }

    public function completeCampaign(string $id): void
    {
        $campaign = Campaign::findOrFail($id);
        $this->authorize('update', $campaign);

        if ($campaign->status !== CampaignStatus::Active) {
            session()->flash('error', __('campaigns.error_campaign_not_active'));

            return;
        }

        $previousStatus = $campaign->status;
        $campaign->status = CampaignStatus::Completed;
        $campaign->save();

        Log::info('Campaign completed', [
            'entity_id' => $campaign->id,
            'owner_id' => $campaign->owner_id,
            'previous_status' => $previousStatus->value,
            'new_status' => 'completed',
        ]);

        // Notify all approved participants (excluding owner) that the campaign was completed
        try {
            $approvedParticipants = $campaign->participants()
                ->where('status', 'approved')
                ->where('user_id', '!=', $campaign->owner_id)
                ->with('user')
                ->get();

            foreach ($approvedParticipants as $participant) {
                if ($participant->user === null) {
                    continue;
                }
                app(NotificationService::class)->send(
                    $participant->user,
                    new EntityCompleted($campaign),
                    NotificationCategory::CampaignCompleted
                );
            }
        } catch (\Throwable $e) {
            Log::error('notification.campaign_completed_dispatch_failed', [
                'campaign_id' => $campaign->id,
                'error' => $e->getMessage(),
            ]);
        }

        session()->flash('success', __('campaigns.flash_campaign_completed'));
    }

    // Invitation accept/decline actions provided by HandlesInvitations

    /** @return class-string<CampaignParticipant> */
    protected function invitationParticipantClass(): string
    {
        return CampaignParticipant::class;
    }
}
