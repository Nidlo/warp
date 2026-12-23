<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\PlatformFeeOverrideResource\Pages;
use App\Models\PlatformFeeOverride;
use App\Models\User;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Per-designer platform fee override. The default rate
 * lives in `config/fees.php` (10%, min 1 GHS); rows here override that for a
 * specific designer (e.g. promotional onboarding deal, partnership rate).
 * Unique per designer at the DB level - editing replaces the existing row.
 */
class PlatformFeeOverrideResource extends Resource
{
    protected static ?string $model = PlatformFeeOverride::class;

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $navigationGroup = 'Money';

    protected static ?string $navigationParentItem = 'Fee settings';

    protected static ?string $navigationLabel = 'Commission overrides';

    protected static ?int $navigationSort = 24;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['designer', 'setter']);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Commission override')
                    ->icon('heroicon-o-receipt-percent')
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
                            ->unique(ignoreRecord: true),
                        TextInput::make('rate')
                            ->label('Rate (%)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->required()
                            ->suffix('%')
                            ->helperText('Whole percent (0 to 100). Default platform rate is 10%; override only for special cases.'),
                        Textarea::make('reason')
                            ->label('Reason')
                            ->placeholder('Onboarding partner deal: first 6 months at 5%.')
                            ->required()
                            ->minLength(10)
                            ->maxLength(500)
                            ->columnSpanFull(),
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
                TextColumn::make('rate')
                    ->label('Rate')
                    ->formatStateUsing(fn (int $state): string => $state.'%')
                    ->sortable(),
                TextColumn::make('reason')
                    ->limit(60)
                    ->placeholder('-'),
                TextColumn::make('setter.full_name')
                    ->label('Set by')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('updated_at')
                    ->label('Last updated')
                    ->since()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('rate_bracket')
                    ->label('Rate bracket')
                    ->options([
                        'low' => '0-5%',
                        'mid' => '6-9%',
                        'high' => '11%+',
                    ])
                    ->query(fn (Builder $q, array $data): Builder => match ($data['value'] ?? null) {
                        'low' => $q->where('rate', '<=', 5),
                        'mid' => $q->whereBetween('rate', [6, 9]),
                        'high' => $q->where('rate', '>=', 11),
                        default => $q,
                    }),
            ])
            ->bulkActions([]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPlatformFeeOverrides::route('/'),
            'create' => Pages\CreatePlatformFeeOverride::route('/create'),
            'edit' => Pages\EditPlatformFeeOverride::route('/{record}/edit'),
        ];
    }
}
