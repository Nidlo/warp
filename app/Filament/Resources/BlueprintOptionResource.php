<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\BlueprintOptionResource\Pages;
use App\Models\BlueprintOption;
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
use Illuminate\Support\Str;

/**
 * Admin moderation surface for the user-extensible blueprint option lookup.
 * Users can add new entries from the order create / edit flow (garment_type,
 * fabric_type, occasion, neckline, ...); those land as is_pending=true and
 * stay out of public dropdowns until an admin approves here. Admin can also
 * recategorise misfiled entries and disable junk submissions.
 */
class BlueprintOptionResource extends Resource
{
    protected static ?string $model = BlueprintOption::class;

    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?string $navigationGroup = 'Catalog';

    protected static ?string $navigationLabel = 'Blueprint options';

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'label';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Blueprint option')
                ->icon('heroicon-o-rectangle-stack')
                ->schema([
                    Select::make('category')
                        ->required()
                        ->searchable()
                        ->options(fn (): array => self::categoryOptions())
                        ->helperText('Move a misfiled entry by changing its category here.'),
                    TextInput::make('label')
                        ->required()
                        ->maxLength(150)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function ($state, $set, $get): void {
                            if (empty($get('value')) && ! empty($state)) {
                                $set('value', Str::slug((string) $state, '_'));
                            }
                        }),
                    TextInput::make('value')
                        ->required()
                        ->maxLength(100)
                        ->helperText('Slug-like identifier - auto-derived from label, edit if needed. Must be unique within category.'),
                    Toggle::make('is_active')
                        ->default(true)
                        ->helperText('Inactive options are hidden from public dropdowns and admin filters.'),
                    Toggle::make('is_pending')
                        ->helperText('Pending entries stay out of public dropdowns until you flip this off.'),
                    Toggle::make('is_default')
                        ->helperText('Marks a curated/seeded entry. User-submitted ones default to off.'),
                    TextInput::make('sort_order')
                        ->numeric()
                        ->default(0)
                        ->helperText('Lower numbers appear first within a category.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('category')
                    ->badge()
                    ->color('gray')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('label')
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                TextColumn::make('value')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                ToggleColumn::make('is_active'),
                TextColumn::make('is_pending')
                    ->label('Pending')
                    ->state(fn (BlueprintOption $record): ?string => $record->is_pending ? 'Pending' : null)
                    ->badge()
                    ->color('warning')
                    ->placeholder('-'),
                TextColumn::make('is_default')
                    ->label('Default')
                    ->state(fn (BlueprintOption $record): ?string => $record->is_default ? 'Default' : null)
                    ->badge()
                    ->color('gray')
                    ->placeholder('-'),
                TextColumn::make('createdBy.email')
                    ->label('Added by')
                    ->placeholder('- seed -')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->since()
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('category')
                    ->options(fn (): array => self::categoryOptions()),
                TernaryFilter::make('is_pending')
                    ->label('Pending approval'),
                TernaryFilter::make('is_active'),
                TernaryFilter::make('is_default')
                    ->label('Default (seeded)'),
            ])
            ->bulkActions([
                BulkAction::make('approve')
                    ->label('Approve (publish)')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(fn (Collection $records) => $records->each->update([
                        'is_pending' => false,
                        'is_active' => true,
                    ])),
                BulkAction::make('disable')
                    ->label('Disable')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(fn (Collection $records) => $records->each->update([
                        'is_active' => false,
                    ])),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBlueprintOptions::route('/'),
            'create' => Pages\CreateBlueprintOption::route('/create'),
            'edit' => Pages\EditBlueprintOption::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()->with('createdBy');
    }

    /**
     * @return array<string, string>
     */
    private static function categoryOptions(): array
    {
        $existing = BlueprintOption::query()
            ->select('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->all();

        return array_combine($existing, array_map(
            fn (string $c): string => Str::headline(str_replace('_', ' ', $c)),
            $existing,
        ));
    }
}
