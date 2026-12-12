<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Filament\Resources\VerificationDocumentResource\Pages;
use App\Models\VerificationDocument;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * AD-NIDLO-VERIFY-01..08 - KYC review queue. Designers upload documents
 * via the PWA; admins approve / reject here. Approve flips
 * `users.is_verified=true` so the verified badge appears on public profiles.
 * Bulk actions are deliberately disabled - every decision is per-document
 * with a required reason on reject.
 */
class VerificationDocumentResource extends Resource
{
    protected static ?string $model = VerificationDocument::class;

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Verification queue';

    protected static ?int $navigationSort = 10;

    public static function getNavigationBadge(): ?string
    {
        $count = static::getModel()::query()
            ->where('status', DocumentStatus::Pending)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        $count = (int) (static::getNavigationBadge() ?? 0);

        return $count > 50 ? 'danger' : ($count > 0 ? 'warning' : null);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['user', 'reviewer']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'asc') // oldest first → drains queue
            ->columns([
                ImageColumn::make('document_url')
                    ->getStateUsing(fn (VerificationDocument $record): string => $record->adminFileUrl())
                    ->label('Preview')
                    ->square()
                    ->size(60),
                TextColumn::make('user.full_name')
                    ->label('Designer')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->label('Type')
                    ->formatStateUsing(fn (DocumentType $state): string => match ($state) {
                        DocumentType::NationalId => 'National ID',
                        DocumentType::BusinessRegistration => 'Business reg',
                        DocumentType::Certificate => 'Certificate',
                        DocumentType::PortfolioProof => 'Portfolio proof',
                        DocumentType::Other => 'Other',
                    }),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (DocumentStatus $state): string => match ($state) {
                        DocumentStatus::Pending => 'warning',
                        DocumentStatus::Approved => 'success',
                        DocumentStatus::Rejected => 'danger',
                    }),
                TextColumn::make('created_at')
                    ->label('Uploaded')
                    ->since()
                    ->sortable(),
                TextColumn::make('reviewer.full_name')
                    ->label('Reviewer')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('reviewed_at')
                    ->label('Reviewed')
                    ->since()
                    ->placeholder('-')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(DocumentStatus::cases())->mapWithKeys(fn (DocumentStatus $s) => [$s->value => ucfirst($s->value)])->toArray())
                    ->default(DocumentStatus::Pending->value),
                SelectFilter::make('type')
                    ->label('Document type')
                    ->options(collect(DocumentType::cases())->mapWithKeys(fn (DocumentType $t) => [$t->value => $t->value])->toArray()),
                SelectFilter::make('reviewed_by')
                    ->label('Reviewer')
                    ->options(function (): array {
                        // Only list admins who have actually reviewed at least one document.
                        // Build the display label from full_name → email → phone → id so we
                        // never hand the Select component a null label (Filament typehints
                        // option labels as `string`, not `?string`).
                        return \App\Models\User::query()
                            ->whereIn(
                                'id',
                                VerificationDocument::query()
                                    ->whereNotNull('reviewed_by')
                                    ->select('reviewed_by'),
                            )
                            ->get()
                            ->mapWithKeys(fn (\App\Models\User $u) => [
                                $u->id => $u->full_name ?? $u->email ?? $u->phone ?? (string) $u->id,
                            ])
                            ->toArray();
                    })
                    ->searchable(),
                Filter::make('uploaded_range')
                    ->form([
                        DatePicker::make('from')->label('Uploaded from'),
                        DatePicker::make('until')->label('Uploaded until'),
                    ])
                    ->query(fn (Builder $q, array $data): Builder => $q
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date))),
                Filter::make('rejection_reason')
                    ->form([
                        Select::make('code')
                            ->label('Reject reason')
                            ->options([
                                'unreadable' => 'Unreadable',
                                'expired' => 'Expired',
                                'wrong_type' => 'Wrong type',
                                'forged' => 'Forged',
                                'other' => 'Other',
                            ]),
                    ])
                    ->query(fn (Builder $q, array $data): Builder => $q->when(
                        $data['code'] ?? null,
                        fn (Builder $q, string $code) => $q->where('rejection_reason', 'like', $code.':%'),
                    )),
            ])
            ->bulkActions([]); // intentionally empty - see Principles
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make('Document')
                    ->schema([
                        ImageEntry::make('document_url')
                            ->getStateUsing(fn (VerificationDocument $record): string => $record->adminFileUrl())
                            ->label('Full preview')
                            ->size(640),
                        TextEntry::make('type')
                            ->label('Document type'),
                        TextEntry::make('status')
                            ->badge()
                            ->color(fn (DocumentStatus $state): string => match ($state) {
                                DocumentStatus::Pending => 'warning',
                                DocumentStatus::Approved => 'success',
                                DocumentStatus::Rejected => 'danger',
                            }),
                        TextEntry::make('rejection_reason')
                            ->visible(fn ($record): bool => $record?->rejection_reason !== null),
                    ])->columns(2),

                Section::make('Designer')
                    ->schema([
                        TextEntry::make('user.full_name')->label('Display name'),
                        TextEntry::make('user.email')->label('Email')->placeholder('-'),
                        TextEntry::make('user.phone')->label('Phone'),
                        TextEntry::make('user.country_code')->label('Country'),
                        TextEntry::make('user.designerProfile.bio')
                            ->label('Bio')
                            ->columnSpanFull()
                            ->placeholder('-'),
                    ])->columns(2),

                Section::make('Review trail')
                    ->schema([
                        TextEntry::make('created_at')->label('Uploaded')->dateTime(),
                        TextEntry::make('reviewer.full_name')->label('Reviewed by')->placeholder('-'),
                        TextEntry::make('reviewed_at')->dateTime()->placeholder('-'),
                    ])->columns(3),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVerificationDocuments::route('/'),
            'view' => Pages\ViewVerificationDocument::route('/{record}'),
        ];
    }
}
