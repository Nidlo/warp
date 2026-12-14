<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\RelationManagers;

use App\Enums\ConsentSource;
use App\Enums\NotificationCategory;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The user's consent history, newest first. Read-only: consent changes only
 * through the user's own actions.
 */
class NotificationConsentsRelationManager extends RelationManager
{
    protected static string $relationship = 'notificationConsents';

    protected static ?string $title = 'Messaging consent';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime(),
                TextColumn::make('category')
                    ->formatStateUsing(fn (?NotificationCategory $state): string => $state?->label() ?? 'All')
                    ->placeholder('All'),
                TextColumn::make('channel'),
                IconColumn::make('granted')->boolean(),
                TextColumn::make('source')
                    ->formatStateUsing(fn (ConsentSource $state): string => str_replace('_', ' ', $state->value)),
            ])
            ->headerActions([])
            ->actions([])
            ->bulkActions([]);
    }
}
