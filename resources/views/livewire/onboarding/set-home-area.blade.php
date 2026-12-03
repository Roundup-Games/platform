<div>
    {{-- The one onboarding screen (D353): a heading and the AreaPicker, which
         brings its own suggestion, hub list, search, refinement and Skip. --}}
    <div class="bg-surface-container-lowest rounded-2xl shadow-ambient p-6 sm:p-8 border border-outline-variant/10">
        <h1 class="text-xl font-heading font-semibold text-on-surface mb-1">
            {{ __('location.heading_where_do_you_play') }}
        </h1>

        <livewire:components.area-picker mode="onboarding" />
    </div>
</div>
