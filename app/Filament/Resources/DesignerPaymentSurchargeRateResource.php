<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\DesignerPaymentSurchargeRateResource\Pages;
use App\Models\DesignerPaymentSurchargeRate;
use App\Models\User;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Per-designer override on top of the country
 * surcharge baseline (managed via the "Service fees (country)"
 * resource). Both fields are nullable - a null inherits from the
 * country row, a 0 waives that piece of the surcharge for the
 * designer (e.g. partnership / promotional account).
 * Unique per designer at the DB level - editing replaces the row.
 */
class DesignerPaymentSurchargeRateResource extends Resource
{
    protected static ?string $model = DesignerPaymentSurchargeRate::class;

    protected static ?string $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationGroup = 'Money';

    protected static ?string $navigationParentItem = 'Fee settings';

    protected static ?string $navigationLabel = 'Service fees (designer overrides)';

    protected static ?int $navigationSort = 23;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['designer']);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Designer override')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->schema([
                        Select::make('designer_id')
                            ->label('Designer')
                            ->options(fn (): array => User::query()
                                ->whereHas('designerProfile')
                                ->orderBy('first_name')
                                ->get()
                                ->mapWithKeys(fn (User $u) => [
                                    $u->id => $u->full_name ?? $u->email ?? $u->phone ?? (string) $u->id,
                                ])
                                ->toArray())
                            ->searchable()
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->helperText('One override per designer. Editing replaces it.'),
                        TextInput::make('nidlo_margin_bps')
                            ->label('Margin override (bps)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(5000)
                            ->nullable()
                            ->suffix('bps')
                            ->live(onBlur: true)
                            ->hint(fn ($state): string => is_numeric($state)
                                ? '= '.PaymentSurchargeRateResource::bpsAsPercent((int) $state)
                                : 'Inherits country rate')
                            ->helperText('Leave empty to inherit the country baseline. 0 waives the percentage component entirely.'),
                        TextInput::make('nidlo_margin_cap_pesewas')
                            ->label('Cap override (pesewas)')
                            ->numeric()
                            ->minValue(0)
                            ->nullable()
                            ->suffix('pesewas')
                            ->helperText('Leave empty to inherit the country cap. 100 pesewas = GHS 1.'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('designer.full_name')
                    ->label('Designer')
                    ->searchable(['users.first_name', 'users.last_name']),
                TextColumn::make('nidlo_margin_bps')
                    ->label('Margin')
                    ->formatStateUsing(fn (?int $state): string => $state !== null
                        ? number_format($state / 100, 2).'%'
                        : 'inherit')
                    ->sortable(),
                TextColumn::make('nidlo_margin_cap_pesewas')
                    ->label('Cap')
                    ->formatStateUsing(fn (?int $state): string => $state !== null
                        ? 'GHS '.number_format($state / 100, 2)
                        : 'inherit')
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label('Last updated')
                    ->since()
                    ->sortable(),
            ])
            ->filters([])
            ->bulkActions([]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDesignerPaymentSurchargeRates::route('/'),
            'create' => Pages\CreateDesignerPaymentSurchargeRate::route('/create'),
            'edit' => Pages\EditDesignerPaymentSurchargeRate::route('/{record}/edit'),
        ];
    }
}
