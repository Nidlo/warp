<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Filament\Resources\OrderResource\Pages;
use App\Filament\Resources\OrderResource\RelationManagers\OrderUpdatesRelationManager;
use App\Models\Order;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * AD-NIDLO-ORDER-01..06 - Order monitor surface. Read-only-first list with
 * detail page, OrderUpdate timeline (RelationManager), and two break-glass
 * actions on the detail page (super-admin only): emergency status edit
 * (bypasses OrderService::transition() state-machine for stuck orders) and
 * refund-with-clawback (calls PaymentService::initiateRefund and reverses
 * any successful payouts via PayoutService). No bulk actions, no create.
 */
class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Orders';

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['client', 'designer.designerProfile']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')
                    ->label('Order')
                    ->formatStateUsing(fn (string $state): string => '#'.substr($state, -8))
                    ->copyable()
                    ->copyableState(fn (string $state): string => $state)
                    ->searchable(),
                TextColumn::make('client_display_name')
                    ->label('Client')
                    ->placeholder('-')
                    ->searchable(['client_name'])
                    ->toggleable(),
                TextColumn::make('designer.designerProfile.display_name')
                    ->label('Designer')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (OrderStatus $state): string => match ($state) {
                        OrderStatus::Pending => 'warning',
                        OrderStatus::Confirmed => 'info',
                        OrderStatus::FabricReady, OrderStatus::Cutting, OrderStatus::Sewing, OrderStatus::Finishing => 'primary',
                        OrderStatus::Ready => 'success',
                        OrderStatus::Delivered => 'success',
                        OrderStatus::Cancelled, OrderStatus::Declined => 'danger',
                    }),
                TextColumn::make('confirmed_price')
                    ->label('Gross')
                    ->formatStateUsing(fn (?int $state): string => PaymentResource::formatGhs($state))
                    ->sortable(),
                IconColumn::make('is_rush')
                    ->label('Rush')
                    ->boolean()
                    ->toggleable(),
                TextColumn::make('deadline')
                    ->label('ETA')
                    ->date()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->since()
                    ->sortable(),
                TextColumn::make('time_in_system')
                    ->label('In system')
                    ->state(fn (Order $record): string => $record->timeInSystemLabel())
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(OrderStatus::cases())->mapWithKeys(fn (OrderStatus $s) => [$s->value => ucfirst(str_replace('_', ' ', $s->value))])->toArray()),
                Filter::make('payment_provider')
                    ->form([
                        Select::make('provider')
                            ->options(collect(PaymentProvider::cases())->mapWithKeys(fn (PaymentProvider $p) => [$p->value => ucfirst($p->value)])->toArray()),
                    ])
                    ->query(fn (Builder $q, array $data): Builder => $q
                        ->when($data['provider'] ?? null, fn (Builder $q, $provider) => $q->whereHas('payments', fn (Builder $q) => $q->where('provider', $provider)))),
                Filter::make('created_range')
                    ->form([
                        DatePicker::make('from')->label('Created from'),
                        DatePicker::make('until')->label('Created until'),
                    ])
                    ->query(fn (Builder $q, array $data): Builder => $q
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date))),
                Filter::make('designer_search')
                    ->form([
                        \Filament\Forms\Components\TextInput::make('designer')->label('Designer name or display_name'),
                    ])
                    ->query(fn (Builder $q, array $data): Builder => $q
                        ->when($data['designer'] ?? null, fn (Builder $q, $term) => $q->whereHas('designer', fn (Builder $q) => $q
                            ->where('first_name', 'ilike', "%{$term}%")
                            ->orWhere('last_name', 'ilike', "%{$term}%")
                            ->orWhereHas('designerProfile', fn (Builder $q) => $q->where('display_name', 'ilike', "%{$term}%"))))),
                Filter::make('client_search')
                    ->form([
                        \Filament\Forms\Components\TextInput::make('client')->label('Client name'),
                    ])
                    ->query(fn (Builder $q, array $data): Builder => $q
                        ->when($data['client'] ?? null, fn (Builder $q, $term) => $q
                            ->where('client_name', 'ilike', "%{$term}%")
                            ->orWhereHas('client', fn (Builder $q) => $q
                                ->where('first_name', 'ilike', "%{$term}%")
                                ->orWhere('last_name', 'ilike', "%{$term}%")))),
                \Filament\Tables\Filters\TernaryFilter::make('has_dispute')
                    ->label('Has dispute')
                    ->placeholder('All')
                    ->trueLabel('With dispute')
                    ->falseLabel('Without dispute')
                    ->queries(
                        true: fn (Builder $q) => $q->whereHas('disputes'),
                        false: fn (Builder $q) => $q->whereDoesntHave('disputes'),
                    ),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make('Order')
                    ->description('PII visible - every action on this page is audit-logged.')
                    ->schema([
                        TextEntry::make('id')->label('Order ID')->copyable(),
                        TextEntry::make('status')
                            ->badge()
                            ->color(fn (OrderStatus $state): string => match ($state) {
                                OrderStatus::Pending => 'warning',
                                OrderStatus::Confirmed => 'info',
                                OrderStatus::FabricReady, OrderStatus::Cutting, OrderStatus::Sewing, OrderStatus::Finishing => 'primary',
                                OrderStatus::Ready, OrderStatus::Delivered => 'success',
                                OrderStatus::Cancelled, OrderStatus::Declined => 'danger',
                            }),
                        TextEntry::make('confirmed_price')
                            ->label('Gross')
                            ->formatStateUsing(fn (?int $state): string => PaymentResource::formatGhs($state)),
                        TextEntry::make('is_rush')
                            ->label('Rush')
                            ->badge()
                            ->color(fn ($state): string => $state ? 'warning' : 'gray')
                            ->formatStateUsing(fn ($state): string => $state ? 'Rush order' : 'Standard'),
                        TextEntry::make('deadline')->label('ETA')->date()->placeholder('-'),
                        TextEntry::make('deadline_start')->label('Work-start')->date()->placeholder('-'),
                        TextEntry::make('time_in_system')
                            ->label('Time in system')
                            ->state(fn (Order $record): string => $record->timeInSystemLabel()),
                        TextEntry::make('ready_at')->label('Marked ready')->dateTime()->placeholder('-'),
                        TextEntry::make('delivered_at')->dateTime()->placeholder('-'),
                        TextEntry::make('cancelled_at')->dateTime()->placeholder('-'),
                        TextEntry::make('cancel_reason')->placeholder('-')->columnSpanFull(),
                        TextEntry::make('notes')->placeholder('-')->columnSpanFull(),
                    ])->columns(3),

                Section::make('Parties')
                    ->schema([
                        TextEntry::make('client.full_name')->label('Client')->placeholder('-'),
                        TextEntry::make('client.phone')->label('Client phone')->copyable()->placeholder('-'),
                        TextEntry::make('client_name')->label('Walk-in name')->placeholder('-'),
                        TextEntry::make('client_phone')->label('Walk-in phone')->placeholder('-'),
                        TextEntry::make('designer.designerProfile.display_name')->label('Designer')->placeholder('-'),
                        TextEntry::make('designer.phone')->label('Designer phone')->copyable()->placeholder('-'),
                    ])->columns(3),

                Section::make('Measurements snapshot')
                    ->description('Read-only - measurements are captured at order time and do not update if the user later edits their saved profile.')
                    ->schema([
                        TextEntry::make('measurements_json')
                            ->label('Measurements')
                            ->columnSpanFull()
                            ->state(fn (Order $record): string => PaymentResource::prettyJson($record->measurement?->data))
                            ->extraAttributes(['class' => 'whitespace-pre font-mono text-xs']),
                    ]),

                Section::make('Blueprint')
                    ->schema([
                        TextEntry::make('blueprint_json')
                            ->label('Blueprint')
                            ->columnSpanFull()
                            ->state(fn (Order $record): string => PaymentResource::prettyJson($record->blueprint))
                            ->extraAttributes(['class' => 'whitespace-pre font-mono text-xs']),
                    ]),
            ]);
    }

    /**
     * @return array<class-string>
     */
    public static function getRelations(): array
    {
        return [
            OrderUpdatesRelationManager::class,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'view' => Pages\ViewOrder::route('/{record}'),
        ];
    }
}
