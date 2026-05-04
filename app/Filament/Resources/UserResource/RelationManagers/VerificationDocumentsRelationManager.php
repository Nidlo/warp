<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\RelationManagers;

use App\Enums\DocumentStatus;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class VerificationDocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'verificationDocuments';

    protected static ?string $title = 'Verification documents';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('type')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('type')->badge(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (DocumentStatus $state): string => match ($state) {
                        DocumentStatus::Pending => 'warning',
                        DocumentStatus::Approved => 'success',
                        DocumentStatus::Rejected => 'danger',
                    }),
                TextColumn::make('reviewed_at')->since()->placeholder('—'),
                TextColumn::make('rejection_reason')->limit(40)->placeholder('—'),
                TextColumn::make('created_at')->label('Uploaded')->since()->sortable(),
            ])
            ->headerActions([])
            ->actions([])
            ->bulkActions([]);
    }
}
