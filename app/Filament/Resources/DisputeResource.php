<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Filament\Resources\DisputeResource\Pages;
use App\Filament\Resources\DisputeResource\RelationManagers\DisputeEvidenceRelationManager;
use App\Models\Dispute;
use App\Models\User;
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
 * AD-NIDLO-DISPUTE-01..06 - Dispute admin surface. Read+workflow Resource;
 * mutations are gated to support+super-admin via DisputePolicy. Workflow
 * lives on ViewDispute as header actions, not on the list (bulk-resolve
 * would be too dangerous).
 */
class DisputeResource extends Resource
{
    protected static ?string $model = Dispute::class;

    protected static ?string $navigationIcon = 'heroicon-o-scale';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Disputes';

    protected static ?int $navigationSort = 5;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['order', 'openedBy', 'assignedTo']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')
                    ->label('Dispute')
                    ->formatStateUsing(fn (string $state): string => '#'.substr($state, -8))
                    ->copyable()
                    ->copyableState(fn (string $state): string => $state),
                TextColumn::make('order_id')
                    ->label('Order')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : '#'.substr($state, -8))
                    ->placeholder('-'),
                TextColumn::make('openedBy.full_name')->label('Opened by')->placeholder('-')->toggleable(),
                TextColumn::make('assignedTo.full_name')->label('Assignee')->placeholder('-'),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (DisputeStatus $state): string => match ($state) {
                        DisputeStatus::Open => 'warning',
                        DisputeStatus::Investigating => 'info',
                        DisputeStatus::Resolved => 'success',
                        DisputeStatus::Closed => 'gray',
                    }),
                TextColumn::make('resolution')
                    ->badge()
                    ->color('success')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('amount')
                    ->label('Amount')
                    ->formatStateUsing(fn (?int $state): string => PaymentResource::formatGhs($state))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('opened_at')->since()->sortable(),
                TextColumn::make('resolved_at')->since()->placeholder('-')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(DisputeStatus::cases())->mapWithKeys(fn (DisputeStatus $s) => [$s->value => ucfirst($s->value)])->toArray()),
                SelectFilter::make('resolution')
                    ->options(collect(DisputeResolution::cases())->mapWithKeys(fn (DisputeResolution $r) => [$r->value => ucwords(str_replace('_', ' ', $r->value))])->toArray()),
                SelectFilter::make('assigned_to')
                    ->label('Assignee')
                    ->options(fn (): array => self::topAssigneeOptions()),
                Filter::make('opened_range')
                    ->form([
                        DatePicker::make('from')->label('Opened from'),
                        DatePicker::make('until')->label('Opened until'),
                    ])
                    ->query(fn (Builder $q, array $data): Builder => $q
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('opened_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('opened_at', '<=', $date))),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Dispute')
                ->schema([
                    TextEntry::make('id')->label('Dispute ID')->copyable(),
                    TextEntry::make('status')
                        ->badge()
                        ->color(fn (DisputeStatus $state): string => match ($state) {
                            DisputeStatus::Open => 'warning',
                            DisputeStatus::Investigating => 'info',
                            DisputeStatus::Resolved => 'success',
                            DisputeStatus::Closed => 'gray',
                        }),
                    TextEntry::make('resolution')->badge()->placeholder('-'),
                    TextEntry::make('amount')
                        ->label('Amount')
                        ->formatStateUsing(fn (?int $state): string => PaymentResource::formatGhs($state))
                        ->placeholder('-'),
                    TextEntry::make('reason')->columnSpanFull(),
                    TextEntry::make('resolution_notes')->columnSpanFull()->placeholder('-'),
                    TextEntry::make('opened_at')->dateTime(),
                    TextEntry::make('resolved_at')->dateTime()->placeholder('-'),
                    TextEntry::make('closed_at')->dateTime()->placeholder('-'),
                ])->columns(3),

            Section::make('Parties')
                ->schema([
                    TextEntry::make('order_id')->label('Order ID')->copyable(),
                    TextEntry::make('openedBy.full_name')->label('Opened by')->placeholder('-'),
                    TextEntry::make('assignedTo.full_name')->label('Assigned to')->placeholder('-'),
                ])->columns(3),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private static function topAssigneeOptions(): array
    {
        $ids = Dispute::query()
            ->whereNotNull('assigned_to')
            ->selectRaw('assigned_to, count(*) as c')
            ->groupBy('assigned_to')
            ->orderByDesc('c')
            ->limit(50)
            ->pluck('assigned_to');

        if ($ids->isEmpty()) {
            return [];
        }

        return User::query()
            ->whereIn('id', $ids)
            ->get()
            ->mapWithKeys(fn (User $u) => [
                $u->id => $u->full_name ?? $u->email ?? $u->phone ?? substr((string) $u->id, 0, 8),
            ])
            ->toArray();
    }

    /**
     * @return array<class-string>
     */
    public static function getRelations(): array
    {
        return [
            DisputeEvidenceRelationManager::class,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDisputes::route('/'),
            'view' => Pages\ViewDispute::route('/{record}'),
        ];
    }
}
