<?php

declare(strict_types=1);

namespace App\Filament\Resources\DisputeResource\RelationManagers;

use App\Filament\Resources\PaymentResource;
use App\Models\DisputeEvidence;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * AD-NIDLO-DISPUTE-03 — Read-only evidence timeline. Shows ImageKit
 * attachments + frozen message snapshots that admin can review against
 * the live conversation. Adding evidence is a PWA flow; admin doesn't
 * upload through this surface.
 */
class DisputeEvidenceRelationManager extends RelationManager
{
    protected static string $relationship = 'evidence';

    protected static ?string $title = 'Evidence';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('caption')
            ->defaultSort('created_at', 'asc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime()->sortable(),
                TextColumn::make('kind')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'image' => 'info',
                        'message_snapshot' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('uploadedBy.full_name')->label('Uploaded by')->placeholder('System'),
                TextColumn::make('caption')->wrap()->placeholder('—'),
                TextColumn::make('imagekit_url')
                    ->label('Image')
                    ->url(fn (DisputeEvidence $record): ?string => $record->imagekit_url, shouldOpenInNewTab: true)
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : 'Open ↗')
                    ->placeholder('—'),
                TextColumn::make('snapshot_preview')
                    ->label('Snapshot')
                    ->state(fn (DisputeEvidence $record): string => $record->message_snapshot === null
                        ? '—'
                        : PaymentResource::prettyJson($record->message_snapshot))
                    ->wrap()
                    ->extraAttributes(['class' => 'whitespace-pre font-mono text-xs']),
            ])
            ->headerActions([])
            ->actions([])
            ->bulkActions([]);
    }
}
