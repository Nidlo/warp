<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderResource\RelationManagers;

use App\Enums\OrderStatus;
use App\Models\OrderUpdate;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class OrderUpdatesRelationManager extends RelationManager
{
    protected static string $relationship = 'updates';

    protected static ?string $title = 'Timeline';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('notes')
            ->defaultSort('created_at', 'asc')
            ->modifyQueryUsing(fn ($query) => $query->with('order'))
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('from_status')
                    ->label('From')
                    ->badge()
                    ->color(fn (?OrderStatus $state): string => self::statusColor($state))
                    ->placeholder('-'),
                TextColumn::make('to_status')
                    ->label('To')
                    ->badge()
                    ->color(fn (?OrderStatus $state): string => self::statusColor($state)),
                TextColumn::make('updatedBy.full_name')
                    ->label('Actor')
                    ->placeholder('System'),
                TextColumn::make('actor_origin')
                    ->label('Origin')
                    ->state(fn (OrderUpdate $record): string => self::actorOrigin($record))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Admin' => 'danger',
                        'Designer', 'Client' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('notes')
                    ->label('Notes')
                    ->wrap()
                    ->placeholder('-'),
            ])
            ->headerActions([])
            ->actions([])
            ->bulkActions([]);
    }

    private static function statusColor(?OrderStatus $state): string
    {
        if ($state === null) {
            return 'gray';
        }

        return match ($state) {
            OrderStatus::Pending => 'warning',
            OrderStatus::Confirmed => 'info',
            OrderStatus::FabricReady, OrderStatus::Cutting, OrderStatus::Sewing, OrderStatus::Finishing => 'primary',
            OrderStatus::Ready, OrderStatus::Delivered => 'success',
            OrderStatus::Cancelled, OrderStatus::Declined => 'danger',
        };
    }

    /**
     * Origin badge. Admin marker fires when the actor holds any admin-tier
     * role (super-admin / support / finance / moderator) - the same set used
     * by AppServiceProvider's Filament panel-access guard. Falls back to the
     * order participant role.
     */
    private static function actorOrigin(OrderUpdate $record): string
    {
        $actor = $record->updatedBy;

        if ($actor === null) {
            return 'System';
        }

        if ($actor->hasRole(['super-admin', 'support', 'finance', 'moderator'])) {
            return 'Admin';
        }

        $order = $record->order;

        if ($order !== null) {
            if ((string) $order->client_id === (string) $actor->id) {
                return 'Client';
            }

            if ((string) $order->designer_id === (string) $actor->id) {
                return 'Designer';
            }
        }

        return 'Other';
    }
}
