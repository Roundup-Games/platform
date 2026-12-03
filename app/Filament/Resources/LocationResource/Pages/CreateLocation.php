<?php

namespace App\Filament\Resources\LocationResource\Pages;

use App\Filament\Resources\LocationResource;
use App\Models\Location;
use Filament\Resources\Pages\CreateRecord;

class CreateLocation extends CreateRecord
{
    protected static string $resource = LocationResource::class;

    /**
     * Pack the three Operational Parameters virtual fields into a fresh
     * venue_metadata envelope before the Location is persisted. On create
     * there is no existing record, so seed from an empty array.
     *
     * Delegates to {@see LocationResource::packOperationalParameters()} so
     * the pack logic lives in one place shared with EditLocation.
     *
     * The row also gets the admin source: provenance is where a venue came
     * from, and this page is a creator of its own (M086/S10-T03). The form's
     * source field is read-only and sends nothing. The verified flag is the
     * form's — on by default here, because a venue an admin creates is admin
     * approval (D358); nothing is linked to a hub, which is an explicit
     * action on the saved record (D366).
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = LocationResource::packOperationalParameters($data, []);

        $data['source'] = Location::SOURCE_ADMIN;

        return $data;
    }
}
