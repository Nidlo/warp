<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Filament\Resources\PaymentResource\Pages;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Payment;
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
 * Read-only payments view + manual refund action +
 * provider-dashboard deep-link + replay investigator. Surfaces the full
 * `metadata` JSON (including `applied_event_ids`) so admins can see exactly
 * which webhook events touched a payment when reconciling against gateway logs.
 */
class PaymentResource extends Resource
{
    protected static ?string $model = Payment::class;

    protected static ?string $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $navigationGroup = 'Money';

    protected static ?string $navigationLabel = 'Payments';

    protected static ?int $navigationSort = 20;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['order', 'payer']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('reference')
                    ->label('Reference')
                    ->searchable()
                    ->copyable()
                    ->limit(20),
                TextColumn::make('order_id')
                    ->label('Order')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : substr($state, 0, 8))
                    ->placeholder('-'),
                TextColumn::make('payer.full_name')
                    ->label('Payer')
                    ->placeholder('-')
                    ->searchable(['users.first_name', 'users.last_name', 'users.email']),
                TextColumn::make('provider')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('amount')
                    ->label('Amount')
                    ->formatStateUsing(fn (int $state): string => self::formatGhs($state))
                    ->sortable()
                    ->summarize(Sum::make('total')->label('Total')->formatStateUsing(fn (mixed $state): string => self::formatGhs((int) $state))),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (PaymentStatus $state): string => $state->color()),
                TextColumn::make('paid_at')
                    ->label('Paid')
                    ->since()
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Initiated')
                    ->since()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                self::atelierFilter(),
                SelectFilter::make('provider')
                    ->options(collect(PaymentProvider::cases())->mapWithKeys(fn (PaymentProvider $p) => [$p->value => ucfirst($p->value)])->toArray()),
                SelectFilter::make('status')
                    ->options(collect(PaymentStatus::cases())->mapWithKeys(fn (PaymentStatus $s) => [$s->value => ucfirst($s->value)])->toArray()),
                Filter::make('paid_at_range')
                    ->form([
                        DatePicker::make('from')->label('Paid from'),
                        DatePicker::make('until')->label('Paid until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('paid_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('paid_at', '<=', $date))),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make('Payment')
                    ->icon('heroicon-o-credit-card')
                    ->schema([
                        TextEntry::make('reference')->copyable(),
                        TextEntry::make('amount')
                            ->label('Amount')
                            ->formatStateUsing(fn (int $state): string => self::formatGhs($state)),
                        TextEntry::make('status')
                            ->badge()
                            ->color(fn (PaymentStatus $state): string => $state->color()),
                        TextEntry::make('provider')->badge()->color('gray'),
                        TextEntry::make('method')->label('Method'),
                        TextEntry::make('type')->label('Type'),
                        TextEntry::make('provider_reference')
                            ->label('Provider reference')
                            ->copyable()
                            ->placeholder('-'),
                        TextEntry::make('paid_at')->label('Paid at')->dateTime()->placeholder('-'),
                        TextEntry::make('refunded_at')->label('Refunded at')->dateTime()->placeholder('-'),
                        TextEntry::make('refund_reason')->columnSpanFull()->placeholder('-'),
                    ])->columns(3),

                Section::make('Order + Payer')
                    ->icon('heroicon-o-user')
                    ->schema([
                        TextEntry::make('order_id')->label('Order ID')->copyable(),
                        TextEntry::make('payer.full_name')->label('Payer')->placeholder('-'),
                        TextEntry::make('payer.phone')->label('Payer phone')->placeholder('-'),
                    ])->columns(3),

                Section::make('Webhook + idempotency')
                    ->icon('heroicon-o-code-bracket')
                    ->description('All webhook event ids that have been applied to this payment. >1 means the same event was replayed; the status-machine guards prevent double-credits but admins should investigate.')
                    ->schema([
                        TextEntry::make('metadata_json')
                            ->label('Full metadata')
                            ->columnSpanFull()
                            ->state(fn (Payment $record): string => self::prettyJson($record->metadata))
                            ->extraAttributes(['class' => 'font-mono text-xs', 'style' => 'white-space: pre-wrap']),
                    ]),
            ]);
    }

    /** Rows on one atelier's orders, closed ateliers and deleted orders included. */
    public static function atelierFilter(): SelectFilter
    {
        return SelectFilter::make('atelier')
            ->label('Atelier')
            ->options(fn (): array => Organization::withTrashed()->orderBy('name')->pluck('name', 'id')->all())
            ->searchable()
            ->query(fn (Builder $query, array $data): Builder => $query->when(
                $data['value'] ?? null,
                fn (Builder $q, string $id) => $q->whereIn('order_id', Order::withTrashed()->where('organization_id', $id)->select('id')),
            ));
    }

    public static function formatGhs(?int $pesewas): string
    {
        if ($pesewas === null) {
            return '-';
        }

        return 'GHS '.number_format($pesewas / 100, 2);
    }

    /**
     * Pretty-print metadata for the infolist.
     * Defined as a static helper so RefundResource and the other Money
     * resources reuse one formatter.
     */
    public static function prettyJson(?array $value): string
    {
        if ($value === null || $value === []) {
            return '-';
        }

        $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $encoded === false ? '-' : $encoded;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPayments::route('/'),
            'view' => Pages\ViewPayment::route('/{record}'),
        ];
    }
}
