<?php

namespace App\Filament\Resources;

use App\Enums\VenueType;
use App\Filament\Components\CanonicalIdentityPlaceholders;
use App\Filament\Components\CountrySelect;
use App\Filament\Resources\LocationResource\Pages;
use App\Models\City;
use App\Models\Location;
use App\Services\CityRegistryService;
use App\Services\LocationMergeService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Select as FormSelect;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class LocationResource extends Resource
{
    protected static ?string $model = Location::class;

    protected static ?int $navigationSort = 6;

    public static function getNavigationIcon(): string|BackedEnum|null
    {
        return Heroicon::OutlinedMapPin;
    }

    /**
     * The lifecycle view (D358). This resource is the one reader that opts
     * out of Location's `unmerged` global scope by model: a merged tombstone
     * is listed under Lifecycle = Merged and can be opened from there. Every
     * other reader of Location keeps the scope and never sees a tombstone by
     * accident. Because the scope is gone here, the exclusion is explicit:
     * the lifecycle filter's blank state applies `merged_into_id IS NULL`, so
     * a tombstone is visible only through that filter.
     *
     * Typed as the parent declares it: Eloquent's Builder generic is
     * invariant, so a narrower Builder<Location> is not a valid child type.
     *
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScope('unmerged');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Address and Geocoding')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('name')
                                    ->required()
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                                TextInput::make('address')
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                                // The label of an existing registry row, and nothing
                                // else (D173, D359): no create option, so typed text
                                // never makes a hub. The label is display text, not
                                // the link — locations.city_id is written only by
                                // CityRegistryService::linkToCity() (the list action
                                // below) and a merge. Saving links nothing (D366).
                                Select::make('city')
                                    ->options(fn (): array => static::registryCityOptions())
                                    ->searchable()
                                    ->helperText('The label of an existing city hub (registry). Saving never creates a hub or changes the link: use "Link hub from coordinates" in the list.'),
                                TextInput::make('postal_code')
                                    ->maxLength(20),
                                CountrySelect::make(),
                                Placeholder::make('linked_hub')
                                    ->label('Linked city hub')
                                    ->content(function (?Location $record): string {
                                        $city = self::linkedCityOf($record);

                                        if ($city !== null) {
                                            return "{$city->city} — /cities/{$city->slug} ({$city->curation_state})";
                                        }

                                        if ($record === null) {
                                            return 'Not linked yet. Once saved, use "Link hub from coordinates" in the list.';
                                        }

                                        return $record->latitude !== null && $record->longitude !== null
                                            ? 'Not linked — use "Link hub from coordinates" in the list.'
                                            : 'Not linked — add coordinates, then use "Link hub from coordinates" in the list.';
                                    })
                                    ->columnSpanFull(),
                                ...array_map(
                                    fn (Placeholder $placeholder): Placeholder => $placeholder->visible(
                                        fn (?Location $record): bool => self::linkedCityOf($record) !== null
                                    ),
                                    CanonicalIdentityPlaceholders::make(
                                        fn (?Model $record): ?City => $record instanceof Location ? self::linkedCityOf($record) : null,
                                        'Hub',
                                    ),
                                ),
                                TextInput::make('latitude')
                                    ->numeric()
                                    ->step(0.0000001),
                                TextInput::make('longitude')
                                    ->numeric()
                                    ->step(0.0000001),
                                TextInput::make('place_id')
                                    ->label('Place ID')
                                    ->disabled()
                                    ->maxLength(255),
                                TextInput::make('geohash_4')
                                    ->label('Geohash')
                                    ->disabled()
                                    ->maxLength(255),
                            ]),
                    ]),

                Section::make('Source and Dedup')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                // Read-only provenance: the intake names where a row came
                                // from; the create page stamps the admin source.
                                TextInput::make('source')
                                    ->disabled()
                                    ->maxLength(50),
                                Textarea::make('metadata')
                                    ->rows(3)
                                    ->columnSpanFull(),
                            ]),
                    ]),

                // Read-only (D357, D358): the identity is written only when a
                // host picks a geocoder candidate, and the lifecycle is derived
                // from the verified flag and the merge pointer, never stored.
                // The form shows both and can change neither; a create page
                // has neither yet.
                Section::make('Identity and lifecycle')
                    ->description('Read-only. A venue is identified by its OpenStreetMap object; its lifecycle follows from the verified flag and the merge pointer.')
                    ->visible(fn (?Location $record): bool => $record !== null)
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextEntry::make('lifecycle')
                                    ->badge()
                                    ->color(fn (string $state): string => self::lifecycleColor($state))
                                    ->state(fn (?Location $record): string => self::lifecycleLabel($record)),
                                TextEntry::make('merged_into')
                                    ->label('Merged into')
                                    ->visible(fn (?Location $record): bool => $record !== null && $record->isMerged())
                                    ->state(fn (Location $record): string => self::mergedIntoLabel($record))
                                    ->url(fn (Location $record): ?string => $record->merged_into_id === null ? null : LocationResource::getUrl('edit', ['record' => $record->merged_into_id])),
                                TextEntry::make('osm_identity')
                                    ->label('OSM identity')
                                    ->state(fn (?Location $record): string => self::osmIdentity($record)),
                                TextEntry::make('wikidata_id')
                                    ->label('Wikidata id')
                                    ->state(fn (?Location $record): string => CanonicalIdentityPlaceholders::present($record?->wikidata_id)),
                            ]),
                    ]),

                Section::make('Venue Profile')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Toggle::make('is_verified')
                                    ->label('Verified Venue')
                                    // A venue created here is admin approval (D358): on by
                                    // default on the create page only; the edit form shows
                                    // the stored flag.
                                    ->default(fn (string $operation): bool => $operation === 'create')
                                    // Live: the venue type's requirement below follows this
                                    // toggle on screen.
                                    ->live()
                                    ->helperText('A venue created here is verified from the start. An unverified venue that no game, campaign or event references is removed by the nightly prune after 24 hours.'),
                                Select::make('venue_type')
                                    ->label('Venue Type')
                                    // A verified venue needs a type (D382): the public venue page
                                    // the Verified badge stands for exists only for one that has a
                                    // commercial type (Location::scopePublicVenuePage), and the
                                    // list's verify action asks for the type for the same reason.
                                    ->required(fn (Get $get): bool => (bool) $get('is_verified'))
                                    ->options(collect(VenueType::cases())->mapWithKeys(fn (VenueType $case) => [$case->value => $case->label()])),
                                TextInput::make('website_url')
                                    ->label('Website')
                                    ->url()
                                    ->maxLength(255),
                                Select::make('managed_by')
                                    ->label('Managed By')
                                    ->relationship('managedBy', 'name')
                                    ->searchable(),
                                Textarea::make('venue_notes')
                                    ->rows(3)
                                    ->columnSpanFull(),
                                Textarea::make('venue_metadata')
                                    ->label('Venue metadata (raw envelope)')
                                    ->hint('Read-only. Curate operational fields below; this shows the full JSON envelope including internal keys like approved_from_ticket.')
                                    ->rows(3)
                                    ->columnSpanFull()
                                    ->disabled()
                                    ->formatStateUsing(fn ($state): string => is_array($state) ? json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : ($state ?? '')),
                            ]),
                    ]),

                Section::make('Operational Parameters')
                    ->description('Curated on the venue manager\'s behalf (M056/S05 Option A). Renders on the public venue page when at least one field is populated.')
                    ->schema([
                        Textarea::make('overlap_guidance')
                            ->label('Overlap guidance')
                            ->helperText('How overlapping or back-to-back sessions are handled at this venue.')
                            ->rows(2)
                            ->columnSpanFull()
                            ->maxLength(1000),
                        Textarea::make('fee_display')
                            ->label('Fee display')
                            ->helperText('Cover charge, table fee, or pricing summary shown to attendees.')
                            ->rows(2)
                            ->columnSpanFull()
                            ->maxLength(500),
                        Textarea::make('house_rules')
                            ->label('House rules')
                            ->helperText('Venue-specific rules attendees should know before arriving.')
                            ->rows(3)
                            ->columnSpanFull()
                            ->maxLength(2000),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->limit(30),
                TextColumn::make('drift_status')
                    ->label('Drift')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'duplicate' => 'warning',
                        'stale_geocode' => 'danger',
                        default => 'gray',
                    })
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('address')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('city')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('country')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('latitude')
                    ->toggleable()
                    ->formatStateUsing(fn ($state): string => $state !== null ? number_format((float) $state, 4) : '-'),
                TextColumn::make('longitude')
                    ->toggleable()
                    ->formatStateUsing(fn ($state): string => $state !== null ? number_format((float) $state, 4) : '-'),
                TextColumn::make('source')
                    ->badge()
                    ->toggleable(),
                IconColumn::make('is_verified')
                    ->label('Verified')
                    ->boolean()
                    ->sortable(),
                // The lifecycle (D358) is derived — venueStatus() — so the
                // column has no attribute behind it and is not sortable. Its
                // state is the label itself; colour and tooltip key off it.
                TextColumn::make('lifecycle')
                    ->badge()
                    ->color(fn (string $state): string => self::lifecycleColor($state))
                    ->tooltip(fn (string $state): ?string => self::LIFECYCLE_HINTS[strtolower($state)] ?? null)
                    ->state(fn (Location $record): string => self::lifecycleLabel($record)),
                TextColumn::make('osm_identity')
                    ->label('OSM identity')
                    ->state(fn (Location $record): string => self::osmIdentity($record))
                    ->tooltip(fn (Location $record): ?string => $record->osm_id === null ? null : 'Wikidata: '.CanonicalIdentityPlaceholders::present($record->wikidata_id))
                    ->toggleable(),
                // The venue a tombstone resolves to, as a link to its edit
                // page. Live rows read as absent. The relation is read past
                // the `unmerged` scope (Location::mergedInto()), so a hop in
                // a chain still names its target; the table eager-loads it
                // (modifyQueryUsing below) and a lone record is read with an
                // explicit query, never lazily — the app forbids lazy loading
                // outside production.
                TextColumn::make('merged_into')
                    ->label('Merged into')
                    ->color('primary')
                    ->url(fn (Location $record): ?string => $record->merged_into_id === null ? null : LocationResource::getUrl('edit', ['record' => $record->merged_into_id]))
                    ->state(fn (Location $record): string => $record->merged_into_id === null ? CanonicalIdentityPlaceholders::ABSENT : self::mergedIntoLabel($record))
                    ->toggleable(),
                TextColumn::make('venue_type')
                    ->label('Venue Type')
                    ->badge()
                    ->toggleable()
                    ->formatStateUsing(fn (?VenueType $state): string => $state?->label() ?? '-'),
                TextColumn::make('games_count')
                    ->label('Games')
                    ->counts('games')
                    ->toggleable(),
                TextColumn::make('events_count')
                    ->label('Events')
                    ->counts('events')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('mergedInto'))
            ->filters([
                // This resource reads past the `unmerged` scope (see
                // getEloquentQuery()), so the exclusion is explicit and
                // lives here: the blank state hides tombstones, and only the
                // "merged" state lists them.
                SelectFilter::make('lifecycle')
                    ->label('Lifecycle')
                    ->options(self::LIFECYCLE_LABELS)
                    ->query(fn (Builder $query, array $state): Builder => self::applyLifecycle($query, $state['value'] ?? null)),
                SelectFilter::make('drift_status')
                    ->label('Drift Status')
                    ->options([
                        'clean' => 'Clean',
                        'duplicate' => 'Duplicate',
                        'stale_geocode' => 'Stale Geocode',
                    ]),
                TernaryFilter::make('is_verified')
                    ->label('Verified'),
                SelectFilter::make('venue_type')
                    ->label('Venue Type')
                    ->options(collect(VenueType::cases())->mapWithKeys(fn (VenueType $case) => [$case->value => $case->label()])),
                SelectFilter::make('source')
                    ->label('Source'),
                SelectFilter::make('country')
                    ->label('Country'),
            ])
            ->recordActions([
                EditAction::make(),

                // A tombstone's lifecycle is terminal: it already resolves to
                // its survivor, so no state-changing action is offered on it
                // (it is listed only under Lifecycle = Merged). The one
                // action that would throw also re-checks it server-side, in
                // case a hidden action is ever reached.
                Action::make('verify')
                    ->label('Verify as Venue')
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Verify Location as Venue')
                    ->modalDescription('Mark this location as a verified venue. You will be prompted to select a venue type.')
                    ->visible(fn (Location $record): bool => ! $record->isMerged() && ! $record->is_verified)
                    ->form([
                        FormSelect::make('venue_type')
                            ->label('Venue Type')
                            ->required()
                            ->options(collect(VenueType::cases())->mapWithKeys(fn (VenueType $case) => [$case->value => $case->label()])),
                    ])
                    ->action(function (Location $record, array $data) {
                        $record->update([
                            'is_verified' => true,
                            'venue_type' => $data['venue_type'],
                        ]);
                        Log::info('Location verified via admin panel', [
                            'location_id' => $record->id,
                            'venue_type' => $data['venue_type'],
                            'verified_by' => auth()->id(),
                        ]);
                        Notification::make()
                            ->title('Location verified')
                            ->success()
                            ->send();
                    }),

                Action::make('unverify')
                    ->label('Unverify')
                    ->icon(Heroicon::OutlinedShieldExclamation)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Unverify Location')
                    ->modalDescription('This will remove the verified venue status and clear the venue type. Are you sure?')
                    ->visible(fn (Location $record): bool => ! $record->isMerged() && $record->is_verified)
                    ->action(function (Location $record) {
                        $record->update([
                            'is_verified' => false,
                            'venue_type' => null,
                        ]);
                        Log::info('Location unverified via admin panel', [
                            'location_id' => $record->id,
                            'unverified_by' => auth()->id(),
                        ]);
                        Notification::make()
                            ->title('Location unverified')
                            ->warning()
                            ->send();
                    }),

                // The one admin path to the geocoder (D366): an explicit call
                // on the registry, per location, never a side effect of a save.
                // The edit page carries the same action — it is where a create
                // lands.
                static::linkHubAction(),

                Action::make('merge')
                    ->label('Merge into…')
                    ->icon(Heroicon::OutlinedArrowRightCircle)
                    ->color('gray')
                    ->visible(fn (Location $record): bool => ! $record->isMerged())
                    ->modalWidth(Width::Large)
                    ->modalHeading('Merge Location')
                    ->modalDescription('Select the venue this duplicate should resolve to. Every reference (games, events, campaigns) moves to the target, and this location becomes a tombstone instead of being deleted: its id and old URL keep resolving to the target, while it leaves every listing. It stays visible here under Lifecycle = Merged.')
                    ->form([
                        FormSelect::make('target_location_id')
                            ->label('Target Location')
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => Location::query()
                                ->where('name', 'like', "%{$search}%")
                                ->limit(50)
                                ->pluck('name', 'id')
                                ->toArray())
                            ->getOptionLabelUsing(fn (string $value): ?string => Location::find($value)?->name),
                    ])
                    ->action(function (Location $record, array $data) {
                        // A hidden action is normally refused before it
                        // mounts; this re-check makes the closure safe by
                        // construction. A tombstone already resolves somewhere
                        // and never merges again (the service would throw).
                        if ($record->isMerged()) {
                            Notification::make()
                                ->title('Already merged')
                                ->body('This location is a tombstone that already resolves to the venue it was merged into. It cannot be merged again.')
                                ->danger()
                                ->send();

                            return;
                        }

                        // Under the `unmerged` scope on purpose: a tombstone
                        // is never a target, and an unknown id reads as
                        // "not found" below.
                        $target = Location::find($data['target_location_id']);

                        if (! $target instanceof Location) {
                            Notification::make()
                                ->title('Target location not found')
                                ->danger()
                                ->send();

                            return;
                        }

                        if ($target->is($record)) {
                            Notification::make()
                                ->title('Cannot merge a location into itself')
                                ->danger()
                                ->send();

                            return;
                        }

                        $result = app(LocationMergeService::class)->merge($record, $target, auth()->user());

                        Notification::make()
                            ->title('Locations merged successfully')
                            ->success()
                            ->body(sprintf(
                                'Moved %d games, %d events, %d campaigns to %s. The duplicate is kept as a tombstone that resolves to it; it is listed only under Lifecycle = Merged.',
                                $result['games'],
                                $result['events'],
                                $result['campaigns'],
                                $target->name
                            ))
                            ->send();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            LocationResource\RelationManagers\GamesRelationManager::class,
            LocationResource\RelationManagers\EventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLocations::route('/'),
            'create' => Pages\CreateLocation::route('/create'),
            'edit' => Pages\EditLocation::route('/{record}/edit'),
        ];
    }

    /**
     * The lifecycle labels (D358), keyed by Location::VENUE_STATUS_* — one
     * source for the table badge, the lifecycle filter and the form entry.
     *
     * @var array<string, string>
     */
    public const LIFECYCLE_LABELS = [
        Location::VENUE_STATUS_SUGGESTED => 'Suggested',
        Location::VENUE_STATUS_VERIFIED => 'Verified',
        Location::VENUE_STATUS_MERGED => 'Merged',
    ];

    /**
     * What each lifecycle state means, shown as the badge's tooltip.
     *
     * @var array<string, string>
     */
    public const LIFECYCLE_HINTS = [
        Location::VENUE_STATUS_SUGGESTED => 'Entered by a host and reusable through dedupe; not listed publicly and no page.',
        Location::VENUE_STATUS_VERIFIED => 'Verified: the gate for a public venue page. The page itself also needs a venue type that is a public place (a café, store or library).',
        Location::VENUE_STATUS_MERGED => 'A tombstone: its id and old URL resolve to the venue it was merged into. Hidden from every listing except Lifecycle = Merged.',
    ];

    /**
     * The lifecycle state as a query predicate — the SQL form of
     * Location::venueStatus(), which is derived and has no column.
     *
     * The blank state is the default listing and applies
     * `merged_into_id IS NULL`: this resource's query reads past the
     * `unmerged` scope (getEloquentQuery()), so a tombstone is visible only
     * when the filter asks for "merged".
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function applyLifecycle(Builder $query, ?string $lifecycle): Builder
    {
        $live = $query->qualifyColumn('merged_into_id');

        return match ($lifecycle) {
            Location::VENUE_STATUS_SUGGESTED => $query->whereNull($live)->where('is_verified', false),
            Location::VENUE_STATUS_VERIFIED => $query->whereNull($live)->where('is_verified', true),
            Location::VENUE_STATUS_MERGED => $query->whereNotNull($live),
            default => $query->whereNull($live),
        };
    }

    /**
     * The lifecycle label of a row (Suggested / Verified / Merged), or the
     * absent marker when there is no record yet.
     */
    public static function lifecycleLabel(?Location $location): string
    {
        if ($location === null) {
            return CanonicalIdentityPlaceholders::ABSENT;
        }

        return self::LIFECYCLE_LABELS[$location->venueStatus()];
    }

    /**
     * The badge colour of a lifecycle state or label (either case).
     */
    public static function lifecycleColor(string $state): string
    {
        return match (strtolower($state)) {
            Location::VENUE_STATUS_VERIFIED => 'success',
            Location::VENUE_STATUS_MERGED => 'danger',
            default => 'gray',
        };
    }

    /**
     * A venue's OpenStreetMap identity as one string (D357): the object
     * type, its id and its class — "node 1234567 (amenity)". A row without
     * one (a legacy row, or a place the host typed with no geocoder hit)
     * reads as absent.
     */
    public static function osmIdentity(?Location $location): string
    {
        if ($location === null || $location->osm_id === null) {
            return CanonicalIdentityPlaceholders::ABSENT;
        }

        return sprintf(
            '%s %d (%s)',
            CanonicalIdentityPlaceholders::osmType($location->osm_type),
            $location->osm_id,
            CanonicalIdentityPlaceholders::present($location->osm_class),
        );
    }

    /**
     * The name of the venue a tombstone was merged into, as the "Merged
     * into" label. Location::mergedInto() reads past the `unmerged` scope,
     * so the target of a hop in a chain is still found.
     *
     * An explicit query unless the relation is already loaded (the table
     * eager-loads it): lazy loading is disabled outside production.
     */
    public static function mergedIntoLabel(Location $location): string
    {
        $target = $location->relationLoaded('mergedInto')
            ? $location->getRelation('mergedInto')
            : $location->mergedInto()->first();

        return $target instanceof Location
            ? $target->name
            : CanonicalIdentityPlaceholders::ABSENT;
    }

    /**
     * The three operational-parameter virtual fields surfaced in the form
     * (M056/S05). Stored as sub-keys on the venue_metadata JSON envelope;
     * these are the only sub-keys that may reach the public venue page
     * (see the whitelist map in venue-detail.blade.php).
     */
    public const OPERATIONAL_PARAMETER_KEYS = [
        'overlap_guidance',
        'fee_display',
        'house_rules',
    ];

    /**
     * Normalize a single operational-parameter form value.
     *
     * Empty strings are normalized to null so the public venue page's
     * hide-when-empty check stays simple. Non-string values (null) pass
     * through unchanged.
     */
    public static function normalizeOperationalParameter(mixed $value): ?string
    {
        if (! is_string($value)) {
            // Non-string values (null at minimum — callers should never
            // pass arrays/scalars) normalize to null so the public venue
            // page hide-when-empty check stays simple.
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * The one admin path to the geocoder (D366): an explicit call on the
     * registry, per location, never a side effect of a save. Offered in the
     * list and on the edit page — the page Filament lands on after a create,
     * where a back-office venue is one click from its hub.
     */
    public static function linkHubAction(): Action
    {
        return Action::make('linkHub')
            ->label('Link hub from coordinates')
            ->icon(Heroicon::OutlinedMap)
            ->color('gray')
            ->visible(fn (Location $record): bool => ! $record->isMerged() && $record->latitude !== null && $record->longitude !== null)
            ->requiresConfirmation()
            ->modalHeading('Link city hub from coordinates')
            ->modalDescription('Resolves the area of these coordinates to one canonical city through the registry — one request to the geocoder unless the area is already known — and links this location to that hub. The typed city label is not changed.')
            ->action(function (Location $record): void {
                $city = app(CityRegistryService::class)->linkToCity($record);

                if ($city === null) {
                    // Why the cell did not resolve is logged by the registry
                    // (cityhub.resolve_failed); this line adds who asked.
                    Log::info('Location hub link unresolved via admin panel', [
                        'location_id' => $record->id,
                        'attempted_by' => auth()->id(),
                    ]);

                    Notification::make()
                        ->title('No city hub resolved')
                        ->body('The geocoder returned no city for the area of these coordinates. The link was not changed and nothing was created.')
                        ->warning()
                        ->send();

                    return;
                }

                Log::info('Location linked to city hub via admin panel', [
                    'location_id' => $record->id,
                    'city_id' => $city->id,
                    'linked_by' => auth()->id(),
                ]);

                Notification::make()
                    ->title('City hub linked')
                    ->body("{$city->city} — /cities/{$city->slug} ({$city->curation_state})")
                    ->success()
                    ->send();
            });
    }

    /**
     * Pack the operational-parameter virtual fields into the venue_metadata
     * envelope, preserving any pre-existing sub-keys (approved_from_ticket,
     * proposed_by_user_id, geocoded_display_name, etc.) and dropping the
     * virtual keys so they never reach the Eloquent model as attribute names.
     *
     * Shared by CreateLocation (seed from []) and EditLocation (seed from
     * the persisted venue_metadata). The two pages previously each had
     * their own copy of this logic — now consolidated so future changes
     * (new field, normalization rule change) live in one place.
     *
     * @param  array<string, mixed>  $data  Form payload.
     * @param  array<string, mixed>|null  $existing  Persisted venue_metadata to merge into (null for create).
     * @return array<string, mixed> The payload with operational keys packed into 'venue_metadata'.
     */
    public static function packOperationalParameters(array $data, ?array $existing = null): array
    {
        $envelope = is_array($existing) ? $existing : [];

        foreach (self::OPERATIONAL_PARAMETER_KEYS as $key) {
            $value = array_key_exists($key, $data) ? $data[$key] : ($envelope[$key] ?? null);
            $envelope[$key] = self::normalizeOperationalParameter($value);
            unset($data[$key]);
        }

        $data['venue_metadata'] = $envelope;

        return $data;
    }

    /**
     * The registry rows' labels as the city Select's options — the whole
     * universe the admin picks a label from, ordered by label for typing.
     * There is no create option: a name that is not a registry row is
     * rejected on save, so typed text never makes a hub (D359, D366). The
     * label is display text, never the link.
     *
     * @return array<string, string>
     */
    public static function registryCityOptions(): array
    {
        return City::query()
            ->orderBy('city')
            ->get(['city'])
            ->mapWithKeys(fn (City $city): array => [$city->city => $city->city])
            ->all();
    }

    /**
     * The registry row a location is linked to, or null when it is not.
     * Loaded through the relation, so the hub entries of a form read cost
     * one query between them.
     */
    private static function linkedCityOf(?Location $location): ?City
    {
        if ($location === null || $location->city_id === null) {
            return null;
        }

        $location->loadMissing('city');

        $city = $location->getRelation('city');

        return $city instanceof City ? $city : null;
    }
}
