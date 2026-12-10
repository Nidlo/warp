<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\RelationManagers;

use App\Enums\OrderStatus;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ClientOrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'clientOrders';

    protected static ?string $title = 'Orders (as client)';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')
                    ->label('Order')
                    ->formatStateUsing(fn (string $state): string => substr($state, 0, 8))
                    ->copyable(),
                TextColumn::make('designer.full_name')
                    ->label('Designer')
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (OrderStatus $state): string => match ($state) {
                        OrderStatus::Pending => 'warning',
                        OrderStatus::Confirmed, OrderStatus::FabricReady, OrderStatus::Cutting,
                        OrderStatus::Sewing, OrderStatus::Finishing => 'info',
                        OrderStatus::Ready => 'warning',
                        OrderStatus::Delivered => 'success',
                        OrderStatus::Cancelled, OrderStatus::Declined => 'danger',
                    }),
                TextColumn::make('confirmed_price')
                    ->label('Price')
                    ->formatStateUsing(fn (?int $state): string => $state === null ? '-' : 'GHS '.number_format($state / 100, 2)),
                TextColumn::make('deadline')->date()->placeholder('-'),
                TextColumn::make('created_at')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(OrderStatus::cases())->mapWithKeys(fn (OrderStatus $s) => [$s->value => ucfirst(str_replace('_', ' ', $s->value))])->toArray()),
            ])
            ->headerActions([])
            ->actions([])
            ->bulkActions([]);
    }
}
