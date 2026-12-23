<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\CountryResource\Pages;
use App\Models\Country;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Master country list (250 seeded). super-admin-only
 * mutations; toggling is_active flips platform access. PhoneValidationService
 * caches active_countries for 300s - the List page exposes a "Bust phone-
 * validation cache" header action that forgets that key.
 */
class CountryResource extends Resource
{
    protected static ?string $model = Country::class;

    protected static ?string $navigationIcon = 'heroicon-o-globe-alt';

    protected static ?string $navigationGroup = 'Catalog';

    protected static ?string $navigationLabel = 'Countries';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Country')
                ->icon('heroicon-o-globe-alt')
                ->schema([
                    TextInput::make('name')->required()->maxLength(120),
                    TextInput::make('iso2')->label('ISO2')->required()->maxLength(2),
                    TextInput::make('iso3')->label('ISO3')->required()->maxLength(3),
                    TextInput::make('phone_code')->label('Phone code')->required()->maxLength(10),
                    TextInput::make('region')->maxLength(120),
                    TextInput::make('subregion')->maxLength(120),
                    TextInput::make('sort_order')->numeric()->default(0),
                    Toggle::make('is_active')->label('Active'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name', 'asc')
            ->columns([
                TextColumn::make('iso2')
                    ->label('Code')
                    ->formatStateUsing(fn (string $state, Country $record): string => trim(($record->emoji ?? '').' '.$state))
                    ->badge()
                    ->color('gray')
                    ->searchable(),
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('iso3')->label('ISO3')->badge()->color('gray')->toggleable(),
                TextColumn::make('phone_code')
                    ->label('Phone code')
                    ->prefix('+')
                    ->searchable(),
                TextColumn::make('region')->badge()->color('gray')->placeholder('-')->toggleable(),
                TextColumn::make('subregion')->badge()->color('gray')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                ToggleColumn::make('is_active')->label('Active'),
                TextColumn::make('sort_order')->label('Order')->sortable()->toggleable(),
                IconColumn::make('phone_starts_with_zero')
                    ->label('Phone starts with 0')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Active'),
                Filter::make('region_search')
                    ->form([
                        TextInput::make('region')->label('Region or subregion'),
                    ])
                    ->query(fn (Builder $q, array $data): Builder => $q
                        ->when($data['region'] ?? null, fn (Builder $q, $term) => $q
                            ->where('region', 'ilike', "%{$term}%")
                            ->orWhere('subregion', 'ilike', "%{$term}%"))),
            ])
            ->bulkActions([]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCountries::route('/'),
            'create' => Pages\CreateCountry::route('/create'),
            'edit' => Pages\EditCountry::route('/{record}/edit'),
        ];
    }
}
