<?php

namespace App\Livewire;

use App\Services\DashboardAssembler;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;

#[Layout('layouts.app')]
class Dashboard extends Component
{
    /**
     * Render the authenticated user's Dashboard.
     *
     * Assembly (mode resolution, section reads, feed blending, quick-action derivation)
     * lives in the Dashboard deep module — {@see DashboardAssembler}. This component is
     * now a thin view-binding adapter: resolve the user, assemble, project to the view
     * contract. See ADR-0001 for the interface decision and the phased migration.
     */
    public function render(): View
    {
        return view(
            'livewire.dashboard',
            ['dashboard' => app(DashboardAssembler::class)->assemble(authenticatedUser())],
        );
    }

    /**
     * Re-render once the area picker has written the member's area (D353).
     *
     * The dashboard re-ask gates its wrapper on the member's area in the view. A
     * child component's write never re-renders its parent by itself, so without
     * this listener the prompt would stay on screen after the member's choice
     * until a full reload. The render re-reads the member — and with it every
     * area-gated section — so nothing needs carrying over here.
     */
    #[On('area-set')]
    public function refreshArea(): void {}
}
