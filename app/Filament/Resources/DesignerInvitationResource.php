<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\DesignerInvitationResource\Pages;
use App\Models\DesignerInvitation;
use Filament\Resources\Resource;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Designer signup is invite-only. Admins issue one-time codes here; a code
 * is shown once at issue time and only its hash is stored.
 */
class DesignerInvitationResource extends Resource
{
    protected static ?string $model = DesignerInvitation::class;

    protected static ?string $navigationIcon = 'heroicon-o-ticket';

    protected static ?string $navigationGroup = 'People';

    protected static ?string $navigationLabel = 'Designer invites';

    protected static ?int $navigationSort = 3;

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('note')->placeholder('-')->wrap(),
                TextColumn::make('status')
                    ->state(fn (DesignerInvitation $record): string => match (true) {
                        $record->used_at !== null => 'Used',
                        $record->isUsable() => 'Unused',
                        default => 'Expired',
                    })
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Used' => 'success',
                        'Unused' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('creator.full_name')->label('Issued by')->placeholder('-'),
                TextColumn::make('created_at')->label('Issued')->since(),
                TextColumn::make('expires_at')->label('Expires')->dateTime()->placeholder('Never'),
                TextColumn::make('user.full_name')->label('Used by')->placeholder('-'),
                TextColumn::make('used_at')->label('Used')->since()->placeholder('Unused'),
            ])
            ->actions([
                // Revoke an unused code (the policy refuses used ones).
                DeleteAction::make()->label('Revoke')->iconButton()->tooltip('Revoke'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDesignerInvitations::route('/'),
        ];
    }
}
