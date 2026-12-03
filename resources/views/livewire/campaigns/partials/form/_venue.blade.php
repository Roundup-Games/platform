{{-- Venue picker.
     Shared by the create form and the edit mode (D317): included with no argument array, so it
     reads the including view's scope — $location_id, $location_instructions. --}}
    <livewire:components.venue-picker :location-id="$location_id" :location-instructions="$location_instructions" />

    {{-- A place the host chose that can no longer be resolved when the campaign saves
         (M086/S05-T03): the picker has been reset, the host chooses again here. --}}
    @error('location_id')
        <p class="mt-2 text-sm text-error" role="alert">{{ $message }}</p>
    @enderror
