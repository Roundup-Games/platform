{{-- Capacity editor (host affordance, Game-specific) --}}

@php
    $approvedCount = $game->approvedParticipantCount();
    $canEdit = $isOwner
        && $game->status->value === 'scheduled'
        && $game->attendance_resolved_at === null;
@endphp

@if($canEdit)
    <section class="bg-surface-container-low rounded-xl shadow-ambient p-6"
             x-data="{ editing: false }">
        <div class="flex items-center justify-between flex-wrap gap-3">
            <h2 class="text-lg font-heading font-bold text-on-surface flex items-center gap-2">
                <span class="material-symbols-outlined text-xl" aria-hidden="true">group_add</span>
                {{ __('location.field_capacity') }}
            </h2>
            <span class="text-sm text-on-surface-variant">
                {{ __('games.label_current_capacity', [
                    'approved' => $approvedCount,
                    'max' => $game->max_players ?: '∞',
                ]) }}
            </span>
        </div>

        {{-- Inline edit form --}}
        <div x-show="!editing" x-cloak class="mt-3">
            <button type="button" @click="editing = true"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg bg-primary/10 text-primary hover:bg-primary/20 transition-colors">
                <span class="material-symbols-outlined text-base" aria-hidden="true">edit</span>
                {{ __('games.action_edit_capacity') }}
            </button>
        </div>

        <form x-show="editing" x-cloak wire:submit.prevent="updateCapacity($wire.capacityNewMax)"
              class="mt-3 flex flex-wrap items-end gap-3">
            <div class="flex-1 min-w-[140px]">
                <label for="capacityNewMax" class="block text-xs font-medium text-on-surface-variant mb-1">
                    {{ __('games.label_max_players') }}
                </label>
                <input id="capacityNewMax" type="number" min="2" max="30"
                    wire:model="capacityNewMax"
                    placeholder="{{ __('games.placeholder_capacity_new_max') }}"
                    class="w-full px-3 py-2 rounded-lg border border-outline-variant bg-surface text-on-surface focus:border-primary focus:ring-1 focus:ring-primary outline-none" />
                @error('capacityNewMax')
                    <p class="mt-1 text-xs text-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="flex gap-2">
                <button type="submit"
                    class="inline-flex items-center gap-1.5 px-4 py-2 bg-primary text-on-primary text-sm font-medium rounded-lg hover:opacity-90 transition-opacity">
                    <span class="material-symbols-outlined text-base" aria-hidden="true">save</span>
                    {{ __('games.action_save_capacity') }}
                </button>
                <button type="button" @click="editing = false; $wire.set('capacityNewMax', null, false)"
                    class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium rounded-lg text-on-surface-variant hover:bg-surface-container-high transition-colors">
                    {{ __('common.action_cancel') }}
                </button>
            </div>
        </form>

    </section>
@endif
