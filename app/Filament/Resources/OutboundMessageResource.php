<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Filament\Resources\OutboundMessageResource\Pages;
use App\Models\OutboundMessage;
use App\Services\Messaging\OutboundMessageLogger;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Read-only log of every outbound SMS / email (OTP + notifications) with
 * Retry + Check status row actions. Bodies are decrypted on view, so the
 * whole surface is gated behind the `messaging.view` permission. No
 * create/edit/delete - rows are written by the application send path and
 * pruned by the retention command.
 */
class OutboundMessageResource extends Resource
{
    protected static ?string $model = OutboundMessage::class;

    protected static ?string $navigationIcon = 'heroicon-o-paper-airplane';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Messages';

    protected static ?int $navigationSort = 8;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('user');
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
                TextColumn::make('channel')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (MessageChannel $state): string => $state->label()),
                TextColumn::make('category')
                    ->badge()
                    ->color('gray')
                    ->searchable(),
                TextColumn::make('provider')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('recipient')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('sender_id')
                    ->label('Sender')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (MessageStatus $state): string => $state->color())
                    ->formatStateUsing(fn (MessageStatus $state): string => $state->label()),
                TextColumn::make('attempts')
                    ->alignCenter()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('channel')
                    ->options(fn (): array => collect(MessageChannel::cases())
                        ->mapWithKeys(fn (MessageChannel $c) => [$c->value => $c->label()])
                        ->toArray()),
                SelectFilter::make('status')
                    ->options(fn (): array => collect(MessageStatus::cases())
                        ->mapWithKeys(fn (MessageStatus $s) => [$s->value => $s->label()])
                        ->toArray()),
                SelectFilter::make('provider')
                    ->options(fn (): array => OutboundMessage::query()
                        ->whereNotNull('provider')
                        ->distinct()
                        ->orderBy('provider')
                        ->pluck('provider', 'provider')
                        ->toArray()),
                SelectFilter::make('category')
                    ->options(fn (): array => OutboundMessage::query()
                        ->select('category')
                        ->distinct()
                        ->orderBy('category')
                        ->pluck('category', 'category')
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
            ->actions([
                ViewAction::make()->iconButton()->tooltip('View'),
                Action::make('retry')
                    ->label('Retry')
                    ->icon('heroicon-o-arrow-path')
                    ->iconButton()
                    ->tooltip('Retry')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('Re-send this message to the same recipient. The attempt count and status update on this row.')
                    // A one-time code is withheld from the log, so there is nothing to re-send.
                    ->visible(fn (OutboundMessage $record): bool => Auth::user()?->can('messaging.retry') === true
                        && ! in_array($record->category, OutboundMessageLogger::REDACTED_CATEGORIES, true))
                    ->action(fn (OutboundMessage $record, Pages\ListOutboundMessages $livewire) => $livewire->retryRecord($record)),
                Action::make('checkStatus')
                    ->label('Check status')
                    ->icon('heroicon-o-signal')
                    ->iconButton()
                    ->tooltip('Check status')
                    ->color('gray')
                    ->visible(fn (OutboundMessage $record): bool => $record->provider_message_id !== null)
                    ->action(fn (OutboundMessage $record, Pages\ListOutboundMessages $livewire) => $livewire->checkStatusRecord($record)),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Delivery')
                ->icon('heroicon-o-paper-airplane')
                ->schema([
                    TextEntry::make('channel')->formatStateUsing(fn (MessageChannel $state): string => $state->label())->badge(),
                    TextEntry::make('status')
                        ->badge()
                        ->color(fn (MessageStatus $state): string => $state->color())
                        ->formatStateUsing(fn (MessageStatus $state): string => $state->label()),
                    TextEntry::make('category')->badge()->color('gray'),
                    TextEntry::make('provider')->placeholder('-'),
                    TextEntry::make('sender_id')->label('Sender ID')->placeholder('-'),
                    TextEntry::make('recipient')->copyable(),
                    TextEntry::make('attempts'),
                    TextEntry::make('provider_message_id')->label('Provider message ID')->placeholder('-')->copyable(),
                    TextEntry::make('sent_at')->dateTime()->placeholder('-'),
                    TextEntry::make('last_attempt_at')->dateTime()->placeholder('-'),
                ])->columns(2),

            Section::make('Content')
                ->icon('heroicon-o-envelope')
                ->schema([
                    TextEntry::make('subject')->placeholder('-')->columnSpanFull(),
                    TextEntry::make('body')->columnSpanFull()->extraAttributes(['class' => 'text-sm', 'style' => 'white-space: pre-wrap']),
                    TextEntry::make('error')->placeholder('-')->columnSpanFull()->color('danger'),
                ]),

            Section::make('Attempt trail')
                ->icon('heroicon-o-clock')
                ->schema([
                    TextEntry::make('meta_json')
                        ->label('Meta')
                        ->columnSpanFull()
                        ->state(fn (OutboundMessage $record): string => PaymentResource::prettyJson($record->meta))
                        ->extraAttributes(['class' => 'font-mono text-xs', 'style' => 'white-space: pre-wrap']),
                ])->collapsed(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOutboundMessages::route('/'),
            'view' => Pages\ViewOutboundMessage::route('/{record}'),
        ];
    }
}
