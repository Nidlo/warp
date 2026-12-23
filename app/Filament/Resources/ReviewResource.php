<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\ReviewResource\Pages;
use App\Models\Review;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only review surface with HideReview action. Reuses
 * existing schema (`hidden_at` + `hide_reason`); the visible scope on Review
 * already filters on `whereNull('hidden_at')`.
 */
class ReviewResource extends Resource
{
    protected static ?string $model = Review::class;

    protected static ?string $navigationIcon = 'heroicon-o-star';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Reviews';

    protected static ?int $navigationSort = 7;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['reviewer', 'designer']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')
                    ->label('Review')
                    ->formatStateUsing(fn (string $state): string => '#'.substr($state, -8))
                    ->copyable()
                    ->copyableState(fn (string $state): string => $state),
                TextColumn::make('reviewer.full_name')->label('Reviewer')->placeholder('-'),
                TextColumn::make('designer.full_name')->label('Designer')->placeholder('-'),
                TextColumn::make('rating')
                    ->formatStateUsing(fn (?int $state): string => $state === null ? '-' : str_repeat('★', $state).str_repeat('☆', 5 - $state))
                    ->color('primary')
                    ->sortable(),
                TextColumn::make('comment')->limit(60)->placeholder('-')->toggleable(),
                TextColumn::make('visibility')
                    ->label('Hidden')
                    ->state(fn (Review $record): string => $record->hidden_at !== null ? 'Hidden' : 'Visible')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Hidden' ? 'warning' : 'gray'),
                TextColumn::make('report_count')->label('Reports')->sortable()->toggleable(),
                TextColumn::make('created_at')->since()->sortable(),
            ])
            ->filters([
                TernaryFilter::make('hidden_at')
                    ->label('Hidden')
                    ->placeholder('All')
                    ->trueLabel('Hidden only')
                    ->falseLabel('Visible only')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('hidden_at'),
                        false: fn (Builder $q) => $q->whereNull('hidden_at'),
                    ),
                SelectFilter::make('rating')
                    ->options([1 => '1★', 2 => '2★', 3 => '3★', 4 => '4★', 5 => '5★']),
                Filter::make('created_range')
                    ->form([
                        DatePicker::make('from')->label('From'),
                        DatePicker::make('until')->label('Until'),
                    ])
                    ->query(fn (Builder $q, array $data): Builder => $q
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date))),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Review')
                ->icon('heroicon-o-star')
                ->schema([
                    TextEntry::make('id')->copyable(),
                    TextEntry::make('rating')
                        ->formatStateUsing(fn (?int $state): string => $state === null ? '-' : str_repeat('★', $state).str_repeat('☆', 5 - $state))
                        ->color('primary'),
                    TextEntry::make('comment')->columnSpanFull()->placeholder('-'),
                    TextEntry::make('reviewer.full_name')->label('Reviewer')->placeholder('-'),
                    TextEntry::make('designer.full_name')->label('Designer')->placeholder('-'),
                    TextEntry::make('order_id')->label('Order')->copyable(),
                    TextEntry::make('created_at')->dateTime(),
                ])->columns(3),

            Section::make('Moderation state')
                ->icon('heroicon-o-eye-slash')
                ->schema([
                    TextEntry::make('hidden_at')->dateTime()->placeholder('Visible'),
                    TextEntry::make('hide_reason')->placeholder('-'),
                    TextEntry::make('report_count')->label('Reports'),
                ])->columns(3),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReviews::route('/'),
            'view' => Pages\ViewReview::route('/{record}'),
        ];
    }
}
