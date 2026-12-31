<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\PaymentProvider;
use App\Enums\PayoutStatus;
use App\Filament\Resources\PayoutResource\Pages;
use App\Models\Payout;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Designer payout queue. Failed payouts can be
 * retried inline; wallet-pending payouts (designer hasn't added a wallet)
 * can have a setup-prompt notification fired; bilateral gateway outages can
 * be unblocked with a manual-override action that records the off-platform
 * transfer details. All destructive actions audit-logged.
 */
class PayoutResource extends Resource
{
    protected static ?string $model = Payout::class;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Money';

    protected static ?string $navigationLabel = 'Payouts';

    protected static ?int $navigationSort = 22;

    public static function getNavigationBadge(): ?string
    {
        $count = static::getModel()::query()
            ->whereIn('status', [PayoutStatus::Failed, PayoutStatus::WalletPending])
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return ($count = (int) (static::getNavigationBadge() ?? 0)) > 0
            ? ($count > 10 ? 'danger' : 'warning')
            : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['designer', 'payment', 'order']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')
                    ->label('Payout')
                    ->formatStateUsing(fn (string $state): string => substr($state, 0, 8))
                    ->copyable()
                    ->copyableState(fn (Payout $r): string => $r->id),
                TextColumn::make('designer.full_name')
                    ->label('Designer')
                    ->placeholder('-')
                    ->searchable(['users.first_name', 'users.last_name']),
                TextColumn::make('gross_amount')
                    ->label('Gross')
                    ->formatStateUsing(fn (int $state): string => PaymentResource::formatGhs($state))
                    ->sortable(),
                TextColumn::make('platform_fee')
                    ->label('Fee')
                    ->formatStateUsing(fn (int $state): string => PaymentResource::formatGhs($state))
                    ->toggleable(),
                TextColumn::make('net_amount')
                    ->label('Net')
                    ->formatStateUsing(fn (int $state): string => PaymentResource::formatGhs($state))
                    ->sortable()
                    ->summarize(Sum::make('total')->label('Total')->formatStateUsing(fn (mixed $state): string => PaymentResource::formatGhs((int) $state))),
                TextColumn::make('recipient_phone')
                    ->label('Recipient')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : '••••'.substr($state, -4))
                    ->placeholder('-'),
                TextColumn::make('provider')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (PayoutStatus $state): string => $state->color()),
                TextColumn::make('needs_reconciliation')
                    ->label('Reconciliation')
                    ->state(fn (Payout $record): ?string => self::reconciliationState($record))
                    ->badge()
                    ->color('warning')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->since()
                    ->sortable(),
                TextColumn::make('transferred_at')
                    ->label('Transferred')
                    ->since()
                    ->placeholder('-')
                    ->toggleable(),
            ])
            ->filters([
                PaymentResource::atelierFilter(),
                SelectFilter::make('status')
                    ->options(collect(PayoutStatus::cases())->mapWithKeys(fn (PayoutStatus $s) => [$s->value => ucfirst(str_replace('_', ' ', $s->value))])->toArray()),
                SelectFilter::make('provider')
                    ->options(collect(PaymentProvider::cases())->mapWithKeys(fn (PaymentProvider $p) => [$p->value => ucfirst($p->value)])->toArray()),
                SelectFilter::make('designer_id')
                    ->label('Designer')
                    ->options(fn (): array => \App\Models\User::query()
                        ->whereIn(
                            'id',
                            \App\Models\Payout::query()->select('designer_id')->distinct(),
                        )
                        ->orderBy('first_name')
                        ->get()
                        ->mapWithKeys(fn (\App\Models\User $u) => [
                            $u->id => $u->full_name ?? $u->email ?? $u->phone ?? (string) $u->id,
                        ])
                        ->toArray())
                    ->searchable(),
                Filter::make('created_at_range')
                    ->form([
                        DatePicker::make('from')->label('Created from'),
                        DatePicker::make('until')->label('Created until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date))),
                Filter::make('transferred_at_range')
                    ->form([
                        DatePicker::make('from')->label('Transferred from'),
                        DatePicker::make('until')->label('Transferred until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('transferred_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('transferred_at', '<=', $date))),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make('Payout')
                    ->icon('heroicon-o-banknotes')
                    ->schema([
                        TextEntry::make('id')->label('Payout ID')->copyable(),
                        TextEntry::make('reference')->label('Internal reference')->copyable()->placeholder('-'),
                        TextEntry::make('provider_reference')->label('Gateway reference')->copyable()->placeholder('-'),
                        TextEntry::make('status')
                            ->badge()
                            ->color(fn (PayoutStatus $state): string => $state->color()),
                        TextEntry::make('needs_reconciliation')
                            ->label('Reconciliation')
                            ->state(fn (Payout $record): ?string => self::reconciliationState($record))
                            ->badge()
                            ->color('warning')
                            ->placeholder('-'),
                        TextEntry::make('provider')->badge()->color('gray'),
                        TextEntry::make('transferred_at')->dateTime()->placeholder('-'),
                    ])->columns(3),

                Section::make('Amounts')
                    ->icon('heroicon-o-calculator')
                    ->schema([
                        TextEntry::make('gross_amount')
                            ->label('Gross')
                            ->formatStateUsing(fn (int $state): string => PaymentResource::formatGhs($state)),
                        TextEntry::make('platform_fee')
                            ->label('Platform fee')
                            ->formatStateUsing(fn (int $state): string => PaymentResource::formatGhs($state)),
                        TextEntry::make('fee_rate')
                            ->label('Fee rate')
                            ->formatStateUsing(fn (?int $state): string => $state === null ? '-' : ($state / 100).'%'),
                        TextEntry::make('net_amount')
                            ->label('Net to designer')
                            ->formatStateUsing(fn (int $state): string => PaymentResource::formatGhs($state)),
                    ])->columns(4),

                Section::make('Recipient')
                    ->icon('heroicon-o-device-phone-mobile')
                    ->schema([
                        TextEntry::make('designer.full_name')->label('Designer')->placeholder('-'),
                        TextEntry::make('recipient_name')->placeholder('-'),
                        TextEntry::make('recipient_phone')
                            ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : '••••'.substr($state, -4)),
                        TextEntry::make('recipient_network')->placeholder('-'),
                    ])->columns(2),

                Section::make('Linked records')
                    ->icon('heroicon-o-link')
                    ->schema([
                        TextEntry::make('payment_id')->label('Payment ID')->copyable()->placeholder('-'),
                        TextEntry::make('order_id')->label('Order ID')->copyable()->placeholder('-'),
                    ])->columns(2),

                Section::make('Metadata')
                    ->icon('heroicon-o-code-bracket')
                    ->schema([
                        TextEntry::make('metadata_json')
                            ->label('Full metadata')
                            ->columnSpanFull()
                            ->state(fn (Payout $record): string => PaymentResource::prettyJson($record->metadata))
                            ->extraAttributes(['class' => 'font-mono text-xs', 'style' => 'white-space: pre-wrap']),
                    ]),
            ]);
    }

    /**
     * Label for a payout the gateway failed after it was marked paid, which
     * ops must reconcile by hand; null when nothing needs checking.
     */
    private static function reconciliationState(Payout $record): ?string
    {
        return ($record->metadata['needs_reconciliation'] ?? false) === true
            ? 'Needs reconciliation'
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPayouts::route('/'),
            'view' => Pages\ViewPayout::route('/{record}'),
        ];
    }
}
