<?php

namespace App\Filament\Resources;

use App\Filament\Components\CanonicalIdentityPlaceholders;
use App\Filament\Resources\CityResource\Pages;
use App\Filament\Resources\CityResource\RelationManagers;
use App\Models\City;
use App\Services\CityMergeService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use LaraZeus\SpatieTranslatable\Resources\Concerns\Translatable;

/**
 * City hub registry (D171, D359). A row is one canonical city — the
 * OpenStreetMap object the registry resolves once — so this resource has
 * no create flow: curation is triage on top of identity, never row
 * creation. The triage queue (discovered rows) surfaces as the navigation
 * badge.
 */
class CityResource extends Resource
{
    use Translatable;

    protected static ?string $model = City::class;

    protected static ?int $navigationSort = 7;

    public static function getNavigationIcon(): string|BackedEnum|null
    {
        return Heroicon::OutlinedBuildingOffice2;
    }

    /**
     * Triage queue size: discovered-but-never-curated hubs. Admins act on
     * this number; a steady zero means the registry is fully curated.
     */
    public static function getNavigationBadge(): ?string
    {
        $count = City::query()->where('curation_state', 'discovered')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Canonical identity')
                    ->description('The OpenStreetMap city the registry resolved once (D359). Curation steers visibility and copy only — identity never changes here.')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                // Placeholders: display-only, never dehydrated —
                                // a readOnly() TextInput would still submit its
                                // (formatted) state and overwrite identity.
                                Placeholder::make('city')
                                    ->label('City')
                                    ->content(fn (?City $record): string => (string) $record?->city),
                                Placeholder::make('slug')
                                    ->label('Hub URL')
                                    ->content(fn (?City $record): string => $record !== null ? "/cities/{$record->slug} (frozen at discovery)" : ''),
                                ...CanonicalIdentityPlaceholders::make(
                                    fn (?Model $record): ?City => $record instanceof City ? $record : null,
                                ),
                                Placeholder::make('region_prefix')
                                    ->label('Region cell')
                                    ->content(fn (?City $record): string => (string) $record?->region_prefix),
                                Placeholder::make('curation_state')
                                    ->label('Curation state')
                                    ->content(fn (?City $record): string => $record?->curation_state === 'curated' ? 'Curated' : 'Discovered — awaiting triage'),
                            ]),
                    ]),

                Section::make('Display name')
                    ->description('How the hub is named in each language (D390). Filled from OpenStreetMap when the hub took its identity; a language left empty falls back to the registry name. Edit it per locale with the switcher.')
                    ->schema([
                        TextInput::make('display_name')
                            ->label('Name in this language')
                            ->maxLength(120)
                            ->columnSpanFull()
                            ->helperText('What readers of this language see — "München" in German, "Munich" in English. Empty = the registry name.'),
                    ]),

                Section::make('Visibility')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Toggle::make('featured')
                                    ->helperText('Force-qualifies the hub over the activity thresholds and surfaces it on the /discover featured rail. Marking a discovered row featured also promotes it to curated.'),
                                Toggle::make('hidden')
                                    ->helperText('Removes the hub from every public surface (hub, sitemap entry, rail). Hidden wins over featured.'),
                            ]),
                    ]),

                Section::make('Intro')
                    ->description('Curated hero copy rendered on the city hub, per locale. Falls back to the generated copy when empty.')
                    ->schema([
                        Textarea::make('intro')
                            ->rows(3)
                            ->maxLength(2000)
                            ->columnSpanFull(),
                    ]),

                Section::make('SEO')
                    ->description('Per-locale overrides for the hub title tag and meta description. Uncurated locales fall back to the generated copy — edit per locale with the switcher above.')
                    ->schema([
                        TextInput::make('seo_title')
                            ->label('SEO title')
                            ->maxLength(70)
                            ->helperText('Search-result headline (~50-60 chars visible). Empty = generated.'),
                        Textarea::make('seo_description')
                            ->label('Meta description')
                            ->rows(2)
                            ->maxLength(170)
                            ->helperText('Search-result snippet (~150-160 chars visible). Empty = generated.'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('city')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('slug')
                    ->label('Hub URL')
                    ->searchable()
                    ->sortable()
                    ->formatStateUsing(fn (City $record): string => "/cities/{$record->slug}")
                    ->copyable(),
                TextColumn::make('locations_count')
                    ->counts('locations')
                    ->label('Locations')
                    ->sortable(),
                TextColumn::make('curation_state')
                    ->label('State')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'curated' ? 'Curated' : 'Discovered')
                    ->color(fn (string $state): string => $state === 'curated' ? 'success' : 'warning')
                    ->sortable(),
                TextColumn::make('upcoming_activity_count')
                    ->label('Upcoming Activity')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('verified_venues_count')
                    ->label('Verified Venues')
                    ->sortable()
                    ->toggleable(),
                // The member count the scheduled recompute snapshots (S03-T05):
                // the number of members based in the city, as it is — and no
                // number at all until the recompute has written the row.
                TextColumn::make('members_count')
                    ->label('Members')
                    ->sortable()
                    ->toggleable(),
                IconColumn::make('featured')
                    ->boolean()
                    ->sortable(),
                IconColumn::make('hidden')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('recomputed_at')
                    ->label('Recomputed')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('curation_state')
                    ->options([
                        'discovered' => 'Discovered (triage queue)',
                        'curated' => 'Curated',
                    ]),
                TernaryFilter::make('featured'),
                TernaryFilter::make('hidden'),
            ])
            ->defaultSort('city', 'asc')
            ->emptyStateHeading('No city hubs discovered yet')
            ->emptyStateDescription('City hubs appear here when the registry resolves one for a location\'s area — nothing to create by hand. Check the Locations resource if you expected some.')
            ->recordActions([
                Action::make('mergeInto')
                    ->label('Merge into…')
                    ->icon(Heroicon::OutlinedArrowRightCircle)
                    ->color('warning')
                    ->visible(fn (City $record): bool => $record->exists)
                    ->form([
                        Select::make('target_city_id')
                            ->label('Surviving hub')
                            ->options(fn (City $record): array => City::query()
                                ->whereKeyNot($record->getKey())
                                ->orderBy('city')
                                ->get(['id', 'city'])
                                ->mapWithKeys(fn (City $c): array => [$c->id => $c->city.' (/cities/'.$c->slug.')'])
                                ->all())
                            ->required()
                            ->helperText('All locations, alias spellings and the members whose home area is this hub move to the surviving hub. Its spelling becomes a permanent alias — future inputs resolve automatically.'),
                    ])
                    ->action(function (City $record, array $data): void {
                        $target = City::query()->findOrFail($data['target_city_id']);
                        if ($target instanceof City) {
                            app(CityMergeService::class)->merge($record, $target);
                        }
                    }),
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (City $record): bool => $record->locations()->doesntExist()),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCities::route('/'),
            'edit' => Pages\EditCity::route('/{record}/edit'),
        ];
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\LocationsRelationManager::class,
        ];
    }
}
