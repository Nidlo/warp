<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\MomoNetwork;
use App\Filament\Resources\WalletAccountResource\Pages;
use App\Models\WalletAccount;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * AD-NIDLO-PAYOUT-05 — Designer wallet accounts (MoMo payout destinations).
 * Designers manage these via the PWA; admin role here is observation +
 * forced re-resolve via Paystack to defend against the impersonation
 * pattern (audit BE-C3 closure: name on file overwritten with the actual
 * Paystack-resolved holder name).
 */
class WalletAccountResource extends Resource
{
    protected static ?string $model = WalletAccount::class;

    protected static ?string $navigationIcon = 'heroicon-o-wallet';

    protected static ?string $navigationGroup = 'Money';

    protected static ?string $navigationLabel = 'Wallet accounts';

    protected static ?int $navigationSort = 23;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('user');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('user.full_name')
                    ->label('Designer')
                    ->placeholder('—')
                    ->searchable(['users.first_name', 'users.last_name']),
                TextColumn::make('account_name')
                    ->label('Holder name')
                    ->placeholder('—'),
                TextColumn::make('account_number')
                    ->label('Phone / number')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : '••••'.substr($state, -4)),
                TextColumn::make('network')
                    ->badge()
                    ->placeholder('—'),
                IconColumn::make('is_primary')
                    ->label('Primary')
                    ->boolean(),
                IconColumn::make('is_verified')
                    ->label('Verified')
                    ->boolean(),
                TextColumn::make('verified_at')
                    ->label('Verified at')
                    ->since()
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Added')
                    ->since()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('network')
                    ->options(collect(MomoNetwork::cases())->mapWithKeys(fn (MomoNetwork $n) => [$n->value => $n->label()])->toArray()),
                TernaryFilter::make('is_verified')->label('Verified'),
                TernaryFilter::make('is_primary')->label('Primary'),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make('Account')
                    ->schema([
                        TextEntry::make('user.full_name')->label('Designer')->placeholder('—'),
                        TextEntry::make('account_name')->label('Holder name')->placeholder('—'),
                        TextEntry::make('account_number')
                            ->label('Phone / number')
                            ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : '••••'.substr($state, -4)),
                        TextEntry::make('network')->badge()->placeholder('—'),
                        TextEntry::make('type')->badge(),
                        TextEntry::make('is_primary')->badge()->color(fn ($state): string => $state ? 'success' : 'gray')->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No'),
                        TextEntry::make('is_verified')->badge()->color(fn ($state): string => $state ? 'success' : 'warning')->formatStateUsing(fn ($state): string => $state ? 'Verified' : 'Unverified'),
                        TextEntry::make('verified_at')->dateTime()->placeholder('—'),
                    ])->columns(3),

                Section::make('Metadata')
                    ->schema([
                        TextEntry::make('metadata_json')
                            ->label('Full metadata')
                            ->columnSpanFull()
                            ->state(fn (WalletAccount $record): string => PaymentResource::prettyJson($record->metadata))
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
            'index' => Pages\ListWalletAccounts::route('/'),
            'view' => Pages\ViewWalletAccount::route('/{record}'),
        ];
    }
}
