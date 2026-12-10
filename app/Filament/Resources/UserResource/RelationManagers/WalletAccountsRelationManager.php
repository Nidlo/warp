<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class WalletAccountsRelationManager extends RelationManager
{
    protected static string $relationship = 'walletAccounts';

    protected static ?string $title = 'Wallet accounts';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('account_name')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('account_name')->placeholder('-'),
                TextColumn::make('account_number')
                    ->label('Number')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : '••••'.substr($state, -4)),
                TextColumn::make('network')->badge()->placeholder('-'),
                IconColumn::make('is_primary')->label('Primary')->boolean(),
                IconColumn::make('is_verified')->label('Verified')->boolean(),
                TextColumn::make('created_at')->since(),
            ])
            ->headerActions([])
            ->actions([])
            ->bulkActions([]);
    }
}
