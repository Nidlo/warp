<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\DeliveryStatus;
use App\Enums\NotificationCategory;
use App\Filament\Resources\DeliveryLogResource\Pages;
use App\Models\DeliveryLog;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * Every notification send on every channel, with status and estimated
 * cost. Read-only: rows come from the send path and the provider webhooks.
 */
class DeliveryLogResource extends Resource
{
    protected static ?string $model = DeliveryLog::class;

    protected static ?string $navigationIcon = 'heroicon-o-signal';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Deliveries';

    protected static ?int $navigationSort = 9;

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime()->since()->sortable(),
                TextColumn::make('channel')->badge(),
                TextColumn::make('category')->badge()->color('gray'),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (DeliveryStatus $state): string => $state->color()),
                TextColumn::make('cost_estimate_minor')
                    ->label('Cost (USD)')
                    ->formatStateUsing(fn (int $state): string => number_format($state / 1_000_000, 4))
                    ->alignEnd(),
                TextColumn::make('error_code')->placeholder('-')->toggleable(),
                TextColumn::make('provider_message_id')->label('Provider id')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('channel')->options(array_combine(
                    [...NotificationCategory::CHANNELS, 'whatsapp_manual'],
                    [...NotificationCategory::CHANNELS, 'whatsapp_manual'],
                )),
                SelectFilter::make('status')->options(collect(DeliveryStatus::cases())
                    ->mapWithKeys(fn (DeliveryStatus $s): array => [$s->value => ucfirst($s->value)])
                    ->all()),
            ])
            ->actions([])
            ->bulkActions([]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDeliveryLogs::route('/'),
        ];
    }
}
