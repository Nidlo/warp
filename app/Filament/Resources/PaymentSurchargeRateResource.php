<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\PaymentSurchargeRateResource\Pages;
use App\Models\Country;
use App\Models\PaymentSurchargeRate;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Country-level Nidlo service fee added on top of
 * link.amount. Customer pays link + margin (capped); designer receives
 * exactly link.amount and the gateway debits its withdrawal fee from
 * our wallet, funded by the margin. Default for Ghana: 2% / GHS 20
 * cap. Editing is rare (admin action); cache invalidation on save +
 * delete is handled in the Page classes so the SurchargeService picks
 * the new rate up immediately instead of waiting for the 5-min cache
 * TTL.
 */
class PaymentSurchargeRateResource extends Resource
{
    protected static ?string $model = PaymentSurchargeRate::class;

    protected static ?string $navigationIcon = 'heroicon-o-currency-dollar';

    protected static ?string $navigationGroup = 'Money';

    protected static ?string $navigationParentItem = 'Fee settings';

    protected static ?string $navigationLabel = 'Service fees (country)';

    protected static ?int $navigationSort = 22;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Service fee')
                    ->icon('heroicon-o-currency-dollar')
                    ->schema([
                        Select::make('country_code')
                            ->label('Country')
                            ->options(fn (): array => Country::query()
                                ->active()
                                ->orderBy('name')
                                ->get()
                                ->mapWithKeys(fn (Country $c): array => [
                                    $c->iso2 => trim(($c->emoji ?? '').' '.$c->name.' ('.$c->iso2.')'),
                                ])
                                ->toArray())
                            ->searchable()
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->helperText('Active countries only. One row per country - editing replaces it.'),
                        TextInput::make('nidlo_margin_bps')
                            ->label('Margin (basis points)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(5000)
                            ->required()
                            ->suffix('bps')
                            ->live(onBlur: true)
                            ->hint(fn ($state): ?string => is_numeric($state) ? '= '.self::bpsAsPercent((int) $state) : null)
                            ->helperText('100 bps = 1%. Default for Ghana is 200 (2%). Covers the gateway withdrawal fee + platform spread.'),
                        TextInput::make('nidlo_margin_cap_pesewas')
                            ->label('Margin cap (pesewas)')
                            ->numeric()
                            ->minValue(0)
                            ->required()
                            ->suffix('pesewas')
                            ->helperText('Flat cap for large payments. 2000 pesewas = GHS 20. Anything above the cap pays the cap, not the percentage.'),
                        Toggle::make('is_active')
                            ->label('Active')
                            ->default(true)
                            ->helperText('When off, no surcharge is added for this country. Existing payments are unaffected.'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('country_code', 'asc')
            ->columns([
                TextColumn::make('country_code')
                    ->label('Country')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('nidlo_margin_bps')
                    ->label('Margin')
                    ->formatStateUsing(fn (int $state): string => number_format($state / 100, 2).'%')
                    ->sortable(),
                TextColumn::make('nidlo_margin_cap_pesewas')
                    ->label('Cap')
                    ->formatStateUsing(fn (int $state): string => 'GHS '.number_format($state / 100, 2))
                    ->sortable(),
                TextColumn::make('is_active')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Active' : 'Inactive')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray')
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
     * Basis points shown as a percentage, e.g. 250 as "2.50%".
     */
    public static function bpsAsPercent(int $bps): string
    {
        return number_format($bps / 100, 2).'%';
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPaymentSurchargeRates::route('/'),
            'create' => Pages\CreatePaymentSurchargeRate::route('/create'),
            'edit' => Pages\EditPaymentSurchargeRate::route('/{record}/edit'),
        ];
    }
}
