<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Filament\Resources\RefundResource\Pages;
use App\Models\Payment;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * AD-NIDLO-PAY-07 — Finance-team workflow surface for refunds.
 * Shares the `Payment` model with PaymentResource but scopes the query to
 * status=Refunded so the finance team has a focused view. The
 * "Mark manually verified" action handles the common Moolre edge case where
 * the refund happens via the provider dashboard but our DB never sees the
 * webhook (Moolre has no refund webhook).
 */
class RefundResource extends Resource
{
    protected static ?string $model = Payment::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-uturn-left';

    protected static ?string $navigationGroup = 'Money';

    protected static ?string $navigationLabel = 'Refunds';

    protected static ?int $navigationSort = 21;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('status', PaymentStatus::Refunded)
            ->with(['order', 'payer']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('refunded_at', 'desc')
            ->columns([
                TextColumn::make('refunded_at')
                    ->label('Refunded')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('—'),
                TextColumn::make('reference')
                    ->label('Reference')
                    ->copyable()
                    ->limit(20),
                TextColumn::make('payer.full_name')
                    ->label('Payer')
                    ->placeholder('—'),
                TextColumn::make('provider')
                    ->badge()
                    ->color(fn (PaymentProvider $state): string => match ($state) {
                        PaymentProvider::Moolre => 'warning',
                        PaymentProvider::Paystack => 'info',
                    }),
                TextColumn::make('amount')
                    ->label('Original')
                    ->formatStateUsing(fn (int $state): string => PaymentResource::formatGhs($state)),
                TextColumn::make('refund_reason')
                    ->limit(40)
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('manually_verified')
                    ->label('Verified')
                    ->state(fn (Payment $record): string => ($record->metadata['manually_verified'] ?? false) ? 'Yes' : '—')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Yes' ? 'success' : 'gray')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('provider')
                    ->options(collect(PaymentProvider::cases())->mapWithKeys(fn (PaymentProvider $p) => [$p->value => ucfirst($p->value)])->toArray()),
                TernaryFilter::make('manually_verified')
                    ->label('Manually verified')
                    ->placeholder('All')
                    ->trueLabel('Verified only')
                    ->falseLabel('Unverified only')
                    ->queries(
                        true: fn (Builder $q) => $q->whereJsonContains('metadata->manually_verified', true),
                        false: fn (Builder $q) => $q->where(fn (Builder $sub) => $sub->whereNull('metadata->manually_verified')
                            ->orWhereJsonDoesntContain('metadata->manually_verified', true)),
                    ),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make('Refund')
                    ->schema([
                        TextEntry::make('reference')->copyable(),
                        TextEntry::make('amount')
                            ->label('Original amount')
                            ->formatStateUsing(fn (int $state): string => PaymentResource::formatGhs($state)),
                        TextEntry::make('refunded_at')->dateTime()->placeholder('—'),
                        TextEntry::make('refund_reason')->columnSpanFull()->placeholder('—'),
                        TextEntry::make('provider')->badge(),
                        TextEntry::make('provider_reference')->copyable()->placeholder('—'),
                    ])->columns(3),

                Section::make('Manual verification')
                    ->description('Use this when a Moolre refund was processed via the provider dashboard but our DB never received the webhook (Moolre has no refund webhook).')
                    ->schema([
                        TextEntry::make('metadata.manually_verified')
                            ->label('Verified')
                            ->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'Not yet')
                            ->badge()
                            ->color(fn ($state): string => $state ? 'success' : 'gray'),
                        TextEntry::make('metadata.manual_verification_note')
                            ->label('Verification note')
                            ->columnSpanFull()
                            ->placeholder('—'),
                        TextEntry::make('metadata.manually_verified_by')
                            ->label('Verified by')
                            ->placeholder('—'),
                        TextEntry::make('metadata.manually_verified_at')
                            ->label('Verified at')
                            ->placeholder('—'),
                    ])->columns(2),

                Section::make('Webhook + idempotency')
                    ->schema([
                        TextEntry::make('metadata_json')
                            ->label('Full metadata')
                            ->columnSpanFull()
                            ->state(fn (Payment $record): string => PaymentResource::prettyJson($record->metadata))
                            ->extraAttributes(['class' => 'whitespace-pre font-mono text-xs']),
                    ]),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRefunds::route('/'),
            'view' => Pages\ViewRefund::route('/{record}'),
        ];
    }
}
