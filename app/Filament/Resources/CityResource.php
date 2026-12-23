<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\CityResource\Pages;
use App\Models\City;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Actions\BulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;

/**
 * City catalog scoped by country_code. CRUD + inline
 * is_default toggle. Bulk-edit is_default is the only allowed bulk action.
 */
class CityResource extends Resource
{
    protected static ?string $model = City::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationGroup = 'Catalog';

    protected static ?string $navigationLabel = 'Cities';

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('City')
                ->icon('heroicon-o-building-office-2')
                ->schema([
                    TextInput::make('name')->required()->maxLength(120),
                    Select::make('country_code')
                        ->label('Country')
                        ->options(fn (): array => City::query()
                            ->whereNotNull('country_code')
                            ->distinct()
                            ->pluck('country_code', 'country_code')
                            ->toArray())
                        ->required()
                        ->searchable(),
                    Toggle::make('is_default'),
                    Toggle::make('is_pending')->helperText('Set to true if a user added this from onboarding and admin needs to approve.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name', 'asc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('country_code')
                    ->label('Country')
                    ->badge()
                    ->color('gray')
                    ->sortable(),
                ToggleColumn::make('is_default'),
                TextColumn::make('is_pending')
                    ->label('Pending')
                    ->state(fn (City $record): ?string => $record->is_pending ? 'Pending' : null)
                    ->badge()
                    ->color('warning')
                    ->placeholder('-'),
                TextColumn::make('created_at')->since()->sortable()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('country_code')
                    ->label('Country')
                    ->options(fn (): array => City::query()
                        ->whereNotNull('country_code')
                        ->distinct()
                        ->pluck('country_code', 'country_code')
                        ->toArray()),
                TernaryFilter::make('is_default'),
                TernaryFilter::make('is_pending'),
            ])
            ->bulkActions([
                BulkAction::make('edit_default')
                    ->label('Toggle default')
                    ->icon('heroicon-o-star')
                    ->requiresConfirmation()
                    ->action(function (Collection $records, array $data): void {
                        $records->each->update(['is_default' => (bool) $data['is_default']]);
                    })
                    ->form([
                        Toggle::make('is_default')->default(true),
                    ]),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCities::route('/'),
            'create' => Pages\CreateCity::route('/create'),
            'edit' => Pages\EditCity::route('/{record}/edit'),
        ];
    }
}
