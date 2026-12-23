<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\AuditLogResource\Pages;
use App\Models\AuditLog;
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
 * Read-only audit log surface. Filters by actor,
 * action, subject_type, created-range. Resource registers only index + view
 * pages - no create/edit/delete (audit_logs is immutable; the application
 * layer writes via LogsAdminActions and the Resource is the read surface).
 */
class AuditLogResource extends Resource
{
    protected static ?string $model = AuditLog::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Audit logs';

    protected static ?int $navigationSort = 9;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('actor');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime()
                    ->since()
                    ->sortable(),
                TextColumn::make('actor.full_name')
                    ->label('Actor')
                    ->placeholder('System')
                    ->searchable(['users.first_name', 'users.last_name', 'users.email']),
                TextColumn::make('action')
                    ->badge()
                    ->color(fn (string $state): string => self::actionColor($state))
                    ->searchable(),
                TextColumn::make('subject_type')
                    ->label('Subject')
                    ->formatStateUsing(fn (?string $state): string => self::stripModelNamespace($state))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('subject_id')
                    ->label('Subject ID')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : substr($state, -8))
                    ->copyable()
                    ->copyableState(fn (?string $state): string => (string) $state)
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('ip')
                    ->label('IP')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('user_agent')
                    ->label('User agent')
                    ->limit(40)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('action')
                    ->options(fn (): array => AuditLog::query()
                        ->select('action')
                        ->distinct()
                        ->orderBy('action')
                        ->pluck('action', 'action')
                        ->toArray()),
                SelectFilter::make('actor_id')
                    ->label('Actor')
                    ->options(fn (): array => self::topActorOptions()),
                SelectFilter::make('subject_type')
                    ->label('Subject type')
                    ->options(fn (): array => AuditLog::query()
                        ->whereNotNull('subject_type')
                        ->select('subject_type')
                        ->distinct()
                        ->orderBy('subject_type')
                        ->pluck('subject_type', 'subject_type')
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
            Section::make('Action')
                ->icon('heroicon-o-bolt')
                ->schema([
                    TextEntry::make('action')->badge()->color(fn (string $state): string => self::actionColor($state)),
                    TextEntry::make('actor.full_name')->label('Actor')->placeholder('System'),
                    TextEntry::make('actor.email')->label('Actor email')->placeholder('-'),
                    TextEntry::make('created_at')->dateTime()->label('When'),
                ])->columns(2),

            Section::make('Subject')
                ->icon('heroicon-o-cube')
                ->schema([
                    TextEntry::make('subject_type')
                        ->label('Type')
                        ->formatStateUsing(fn (?string $state): string => self::stripModelNamespace($state))
                        ->placeholder('-'),
                    TextEntry::make('subject_id')
                        ->label('ID')
                        ->copyable()
                        ->placeholder('-'),
                ])->columns(2),

            Section::make('Request context')
                ->icon('heroicon-o-globe-alt')
                ->schema([
                    TextEntry::make('ip')->placeholder('-'),
                    TextEntry::make('user_agent')->placeholder('-')->columnSpanFull(),
                ])->columns(2),

            Section::make('Metadata (JSON)')
                ->icon('heroicon-o-code-bracket')
                ->schema([
                    TextEntry::make('metadata_json')
                        ->label('Metadata')
                        ->columnSpanFull()
                        ->state(fn (AuditLog $record): string => PaymentResource::prettyJson($record->metadata))
                        ->extraAttributes(['class' => 'font-mono text-xs', 'style' => 'white-space: pre-wrap']),
                ]),
        ]);
    }

    /**
     * Top 50 actors by audit_logs row count - keeps the actor SelectFilter
     * usable when the table grows past a few thousand rows.
     *
     * @return array<string, string>
     */
    private static function topActorOptions(): array
    {
        $topActorIds = AuditLog::query()
            ->whereNotNull('actor_id')
            ->selectRaw('actor_id, count(*) as c')
            ->groupBy('actor_id')
            ->orderByDesc('c')
            ->limit(50)
            ->pluck('actor_id');

        if ($topActorIds->isEmpty()) {
            return [];
        }

        return User::query()
            ->whereIn('id', $topActorIds)
            ->get()
            ->mapWithKeys(fn (User $u) => [
                $u->id => $u->full_name ?? $u->email ?? $u->phone ?? substr($u->id, 0, 8),
            ])
            ->toArray();
    }

    private static function actionColor(string $action): string
    {
        return match (true) {
            str_starts_with($action, 'user.') => 'info',
            str_starts_with($action, 'designer.') => 'warning',
            str_starts_with($action, 'order.') => 'primary',
            str_starts_with($action, 'payment.') => 'success',
            str_starts_with($action, 'refund.') => 'success',
            str_starts_with($action, 'payout.') => 'success',
            default => 'gray',
        };
    }

    private static function stripModelNamespace(?string $type): string
    {
        if ($type === null || $type === '') {
            return '-';
        }

        $parts = explode('\\', $type);

        return end($parts) ?: $type;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        // Read-only: no create / edit / delete.
        return [
            'index' => Pages\ListAuditLogs::route('/'),
            'view' => Pages\ViewAuditLog::route('/{record}'),
        ];
    }
}
