<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\SpecializationResource\Pages;
use App\Models\Specialization;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Actions\BulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Specialization catalog. CRUD + 2 inline toggles.
 * Slug auto-generates on create from name (no Spatie HasSlug on this model;
 * applied via mutateFormDataBeforeCreate). Bulk-edit is_quick_filter is the
 * ONLY allowed bulk action per QA spec.
 */
class SpecializationResource extends Resource
{
    protected static ?string $model = Specialization::class;

    protected static ?string $navigationIcon = 'heroicon-o-tag';

    protected static ?string $navigationGroup = 'Catalog';

    protected static ?string $navigationLabel = 'Specializations';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Specialization')
                ->icon('heroicon-o-tag')
                ->schema([
                    TextInput::make('name')->required()->maxLength(120)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function ($state, $set, $get): void {
                            if (empty($get('slug')) && ! empty($state)) {
                                $set('slug', Str::slug((string) $state));
                            }
                        }),
                    TextInput::make('slug')
                        ->maxLength(140)
                        ->helperText('Auto-generates from name when left blank.'),
                    Toggle::make('is_default'),
                    Toggle::make('is_quick_filter')->label('Quick-filter chip on home'),
                    Toggle::make('is_pending')->helperText('Set to true if a designer added this from onboarding and admin needs to approve.'),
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
                ToggleColumn::make('is_default'),
                ToggleColumn::make('is_quick_filter')->label('Quick filter'),
                TextColumn::make('is_pending')
                    ->label('Pending')
                    ->state(fn (Specialization $record): ?string => $record->is_pending ? 'Pending' : null)
                    ->badge()
                    ->color('warning')
                    ->placeholder('-'),
                TextColumn::make('created_at')->since()->sortable()->toggleable(),
            ])
            ->filters([
                TernaryFilter::make('is_default'),
                TernaryFilter::make('is_quick_filter')->label('Quick filter'),
                TernaryFilter::make('is_pending'),
            ])
            ->bulkActions([
                BulkAction::make('edit_quick_filter')
                    ->label('Toggle quick-filter')
                    ->icon('heroicon-o-bolt')
                    ->requiresConfirmation()
                    ->action(function (Collection $records, array $data): void {
                        $records->each->update(['is_quick_filter' => (bool) $data['is_quick_filter']]);
                    })
                    ->form([
                        Toggle::make('is_quick_filter')->default(true),
                    ]),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSpecializations::route('/'),
            'create' => Pages\CreateSpecialization::route('/create'),
            'edit' => Pages\EditSpecialization::route('/{record}/edit'),
        ];
    }
}
