<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\ReportCategory;
use App\Enums\ReportStatus;
use App\Filament\Resources\ReportResource\Pages;
use App\Models\Report;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * AD-NIDLO-MOD-01..02 — Unified report queue across messages / designer
 * profiles / reviews / users. Workflow lives on ViewReport.
 */
class ReportResource extends Resource
{
    protected static ?string $model = Report::class;

    protected static ?string $navigationIcon = 'heroicon-o-flag';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Reports';

    protected static ?int $navigationSort = 6;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['reporter', 'resolvedBy']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')
                    ->label('Report')
                    ->formatStateUsing(fn (string $state): string => '#'.substr($state, -8))
                    ->copyable()
                    ->copyableState(fn (string $state): string => $state),
                TextColumn::make('target_type')
                    ->label('Target')
                    ->formatStateUsing(fn (?string $state): string => self::stripModelNamespace($state)),
                TextColumn::make('target_id')
                    ->label('Target ID')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : substr($state, -8))
                    ->copyable()
                    ->copyableState(fn (?string $state): string => (string) $state)
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('reporter.full_name')->label('Reporter')->placeholder('—'),
                TextColumn::make('category')
                    ->badge()
                    ->color(fn (ReportCategory $state): string => match ($state) {
                        ReportCategory::Spam => 'gray',
                        ReportCategory::Abuse => 'danger',
                        ReportCategory::Fraud => 'danger',
                        ReportCategory::Inappropriate => 'warning',
                        ReportCategory::Other => 'info',
                    }),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (ReportStatus $state): string => match ($state) {
                        ReportStatus::Open => 'warning',
                        ReportStatus::Resolved => 'success',
                        ReportStatus::Dismissed => 'gray',
                    }),
                TextColumn::make('reason')->limit(60)->toggleable(),
                TextColumn::make('created_at')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(ReportStatus::cases())->mapWithKeys(fn (ReportStatus $s) => [$s->value => ucfirst($s->value)])->toArray()),
                SelectFilter::make('category')
                    ->options(collect(ReportCategory::cases())->mapWithKeys(fn (ReportCategory $c) => [$c->value => ucfirst($c->value)])->toArray()),
                SelectFilter::make('target_type')
                    ->options(fn (): array => Report::query()
                        ->whereNotNull('target_type')
                        ->select('target_type')
                        ->distinct()
                        ->pluck('target_type', 'target_type')
                        ->mapWithKeys(fn ($v, $k) => [$k => self::stripModelNamespace($k)])
                        ->toArray()),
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
            Section::make('Report')
                ->schema([
                    TextEntry::make('id')->copyable(),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('category')->badge(),
                    TextEntry::make('target_type')->formatStateUsing(fn (?string $state) => self::stripModelNamespace($state)),
                    TextEntry::make('target_id')->copyable(),
                    TextEntry::make('reporter.full_name')->label('Reporter')->placeholder('—'),
                    TextEntry::make('created_at')->dateTime(),
                    TextEntry::make('resolved_at')->dateTime()->placeholder('—'),
                    TextEntry::make('resolvedBy.full_name')->label('Resolved by')->placeholder('—'),
                ])->columns(3),

            Section::make('Reason + resolution')
                ->schema([
                    TextEntry::make('reason')->columnSpanFull(),
                    TextEntry::make('resolution_notes')->columnSpanFull()->placeholder('—'),
                ]),
        ]);
    }

    private static function stripModelNamespace(?string $type): string
    {
        if ($type === null || $type === '') {
            return '—';
        }
        $parts = explode('\\', $type);

        return end($parts) ?: $type;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReports::route('/'),
            'view' => Pages\ViewReport::route('/{record}'),
        ];
    }
}
