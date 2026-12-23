<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\FashionInterestResource\Pages;
use App\Models\FashionInterest;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

/**
 * Fashion-interest catalog (28 seeded across 4
 * categories: style/occasion/culture/fabric). Slug auto-gen via Spatie
 * HasSlug trait on the model. No bulk actions per QA spec.
 */
class FashionInterestResource extends Resource
{
    protected static ?string $model = FashionInterest::class;

    protected static ?string $navigationIcon = 'heroicon-o-sparkles';

    protected static ?string $navigationGroup = 'Catalog';

    protected static ?string $navigationLabel = 'Fashion interests';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * @return array<string, string>
     */
    private static function categoryOptions(): array
    {
        return [
            'style' => 'Style',
            'occasion' => 'Occasion',
            'culture' => 'Culture',
            'fabric' => 'Fabric',
        ];
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Fashion interest')
                ->icon('heroicon-o-sparkles')
                ->schema([
                    TextInput::make('name')->required()->maxLength(120),
                    Select::make('category')
                        ->options(self::categoryOptions())
                        ->required(),
                    Toggle::make('is_default'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name', 'asc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('slug')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('category')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'style' => 'info',
                        'occasion' => 'warning',
                        'culture' => 'success',
                        'fabric' => 'primary',
                        default => 'gray',
                    }),
                ToggleColumn::make('is_default'),
                TextColumn::make('created_at')->since()->sortable()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('category')->options(self::categoryOptions()),
                TernaryFilter::make('is_default'),
            ])
            ->bulkActions([]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFashionInterests::route('/'),
            'create' => Pages\CreateFashionInterest::route('/create'),
            'edit' => Pages\EditFashionInterest::route('/{record}/edit'),
        ];
    }
}
