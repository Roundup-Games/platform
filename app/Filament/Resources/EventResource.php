<?php

namespace App\Filament\Resources;

use App\Enums\ContentLanguage;
use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Filament\Components\CountrySelect;
use App\Filament\Components\SeoFields;
use App\Filament\Resources\EventResource\Pages;
use App\Filament\Resources\EventResource\RelationManagers\AnnouncementsRelationManager;
use App\Filament\Resources\EventResource\RelationManagers\RegistrationsRelationManager;
use App\Models\Event;
use App\Models\Location;
use App\Rules\PhoneNumberRule;
use App\Services\ScopedRoleService;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use LaraZeus\SpatieTranslatable\Resources\Concerns\Translatable;

class EventResource extends Resource
{
    use Translatable;

    protected static ?string $model = Event::class;

    protected static ?int $navigationSort = 5;

    public static function getNavigationIcon(): string|BackedEnum|null
    {
        return Heroicon::OutlinedCalendar;
    }

    /**
     * Global-admin-only management surface for events (M063/S04/T03).
     *
     * canAccess gates the entire resource — routes AND the navigation
     * item — to global admins (Platform/Games Admin): the Filament
     * listing shows every event, so event-scoped co-organizers must
     * never reach it (the any-scope viewAny leak). Co-organizers
     * manage their single event through the Livewire surface
     * (ManageEvent / ManageRegistrations / EventAnnouncements); see
     * the EventPolicy class docblock for the full scoping model.
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && app(ScopedRoleService::class)->isGlobalAdmin($user);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Event Details')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('name')
                                    ->required()
                                    ->maxLength(255),
                                Select::make('organizer_id')
                                    ->label('Organizer')
                                    ->relationship('organizer', 'name')
                                    ->searchable()
                                    ->required(),
                                Select::make('type')
                                    ->options(collect(EventType::cases())->mapWithKeys(fn (EventType $case) => [$case->value => $case->label()]))
                                    ->required(),
                                Select::make('status')
                                    ->options([
                                        'draft' => 'Draft',
                                        'published' => 'Published',
                                        'registration_open' => 'Registration Open',
                                        'registration_closed' => 'Registration Closed',
                                        'in_progress' => 'In Progress',
                                        'completed' => 'Completed',
                                        'cancelled' => 'Cancelled',
                                    ])
                                    ->default('draft')
                                    ->required(),
                                Select::make('language')
                                    ->label('Content Language')
                                    ->options(collect(ContentLanguage::cases())->mapWithKeys(fn ($case) => [$case->value => $case->label()]))
                                    ->default('en'),
                                Textarea::make('short_description')
                                    ->maxLength(500)
                                    ->columnSpanFull(),
                                Textarea::make('description')
                                    ->rows(4)
                                    ->maxLength(10000)
                                    ->columnSpanFull(),
                            ]),
                    ]),

                Section::make('Schedule')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                DatePicker::make('start_date')
                                    ->required(),
                                DatePicker::make('end_date')
                                    ->required(),
                                // R089: stored UTC instants, entered/displayed on the
                                // admin's wall clock; the DATE pickers are zone-free.
                                DateTimePicker::make('registration_opens_at')
                                    ->label('Registration Opens')
                                    ->timezone(fn (): string => viewer_timezone()),
                                DateTimePicker::make('registration_closes_at')
                                    ->label('Registration Closes')
                                    ->timezone(fn (): string => viewer_timezone()),
                            ]),
                        Textarea::make('rules')
                            ->rows(3)
                            ->columnSpanFull(),
                        Textarea::make('schedule')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),

                Section::make('Venue')
                    ->schema([
                        Select::make('location_id')
                            ->label('Verified Venue')
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->helperText('Link to a verified venue from the directory. Falls back to manual fields below.')
                            ->getSearchResultsUsing(fn (string $search) => Location::where('is_verified', true)
                                ->where(fn ($q) => $q->where('name', 'ILIKE', "%{$search}%")
                                    ->orWhere('city', 'ILIKE', "%{$search}%"))
                                ->limit(20)
                                ->pluck('name', 'id')
                                ->toArray())
                            ->getOptionLabelUsing(fn (?string $value): ?string => $value !== null && $value !== ''
                                ? Location::find($value)?->name
                                : null),
                        Grid::make(2)
                            ->schema([
                                TextInput::make('venue_name')
                                    ->maxLength(255)
                                    ->helperText('Manual venue name if not linked above.'),
                                TextInput::make('venue_address')
                                    ->maxLength(255),
                                TextInput::make('city')
                                    ->maxLength(255),
                                CountrySelect::make(),
                                TextInput::make('postal_code')
                                    ->maxLength(20),
                            ]),
                    ]),

                Section::make('Registration & Capacity')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('max_participants')
                                    ->label('Max Participants')
                                    ->numeric()
                                    ->minValue(1),
                                TextInput::make('individual_registration_fee')
                                    ->label('Individual Fee (cents)')
                                    ->numeric()
                                    ->prefix('¢')
                                    ->live(onBlur: true),
                            ]),
                        // Virtual attribute backed by Event::paddlePriceId()
                        // (metadata.paddle_price_id). Hydrated from the record
                        // explicitly because the accessor is not part of the
                        // model's attributesToArray() payload.
                        TextInput::make('paddle_price_id')
                            ->label('Paddle Price ID')
                            ->maxLength(255)
                            ->rule('starts_with:pri_')
                            ->helperText('Paddle Billing price ID (starts with "pri_") for the one-time ticket checkout. Create it under Products in the Paddle dashboard.')
                            ->visible(fn (Get $get): bool => is_numeric($fee = $get('individual_registration_fee')) && (int) $fee > 0)
                            ->afterStateHydrated(fn (Set $set, ?Event $record) => $set('paddle_price_id', $record?->paddle_price_id)),
                    ]),

                Section::make('Visibility')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Toggle::make('is_public')
                                    ->label('Public')
                                    ->default(true),
                                Toggle::make('is_featured')
                                    ->label('Featured'),
                            ]),
                    ]),

                Section::make('Contact')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('contact_email')
                                    ->email()
                                    ->maxLength(255),
                                TextInput::make('contact_phone')
                                    ->tel()
                                    ->maxLength(255)
                                    ->rule(new PhoneNumberRule)
                                    ->helperText('A phone number such as +49 151 23456789. German numbers may omit the country code.'),
                            ]),
                    ]),

                // ── SEO Overrides ─────────────────────────────
                SeoFields::make(),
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
                ImageColumn::make('organizer.avatar_url')
                    ->label('')
                    ->circular()
                    ->defaultImageUrl(fn (): ?string => null)
                    ->extraImgAttributes(['aria-hidden' => 'true']),
                TextColumn::make('organizer.name')
                    ->label('Organizer')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->badge()
                    ->searchable(),
                TextColumn::make('start_date')
                    ->date()
                    ->sortable(),
                TextColumn::make('end_date')
                    ->date()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (EventStatus $state): string => match ($state) {
                        EventStatus::Published => 'info',
                        EventStatus::RegistrationOpen => 'success',
                        EventStatus::RegistrationClosed => 'warning',
                        EventStatus::InProgress => 'warning',
                        EventStatus::Completed => 'gray',
                        EventStatus::Cancelled => 'danger',
                        default => 'gray',
                    }),
                IconColumn::make('is_public')
                    ->label('Public')
                    ->boolean(),
                IconColumn::make('is_featured')
                    ->label('Featured')
                    ->boolean(),
                TextColumn::make('registrations_count')
                    ->label('Registrations')
                    ->counts('registrations')
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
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
            RegistrationsRelationManager::class,
            AnnouncementsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEvents::route('/'),
            'create' => Pages\CreateEvent::route('/create'),
            'edit' => Pages\EditEvent::route('/{record}/edit'),
        ];
    }
}
