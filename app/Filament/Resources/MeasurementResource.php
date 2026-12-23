<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\MeasurementResource\Pages;
use App\Models\Measurement;
use App\Models\User;
use App\Services\Auth\PhoneValidationService;
use App\Services\Measurement\MeasurementService;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Actions\BulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Support tool for parked walk-in measurements (the offline-client claim
 * flow). Defaults to "Pending only" because that's the support team's
 * primary use case - fixing a typo'd phone or force-claiming an orphan
 * to the right user. Owned measurements stay viewable behind a filter
 * toggle but aren't editable here (the user's own body vault is the
 * source of truth for owned rows).
 *
 * Mirrors the BlueprintOptionResource pattern. Force-claim + delete
 * route through MeasurementService so PII-wipe + audit logging stay in
 * one place.
 */
class MeasurementResource extends Resource
{
    use LogsAdminActions;

    protected static ?string $model = Measurement::class;

    protected static ?string $navigationIcon = 'heroicon-o-scale';

    protected static ?string $navigationGroup = 'Catalog';

    protected static ?string $navigationLabel = 'Measurements';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'label';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Measurement')
                ->icon('heroicon-o-scale')
                ->schema([
                    TextInput::make('label')
                        ->required()
                        ->maxLength(120),
                    TextInput::make('pending_client_phone')
                        ->label('Pending client phone')
                        ->helperText('Walk-in phone this measurement is parked against. Leave empty for owned rows. Normalised to E.164 on save.')
                        ->maxLength(20)
                        ->dehydrateStateUsing(fn (?string $state): ?string => $state === null || $state === ''
                            ? null
                            : PhoneValidationService::normalize($state)
                        ),
                    Placeholder::make('owner')
                        ->label('Owner')
                        ->content(function (?Measurement $record): string {
                            if ($record === null) {
                                return '-';
                            }
                            if ($record->user_id === null) {
                                return 'Pending (no user yet)';
                            }
                            $user = User::find($record->user_id);

                            return $user ? "{$user->getFilamentName()} ({$user->id})" : "User {$record->user_id} (deleted)";
                        }),
                    Placeholder::make('source')
                        ->content(fn (?Measurement $record): string => $record?->source ?? '-'),
                    Placeholder::make('data_mm_summary')
                        ->label('Body data (mm)')
                        ->content(fn (?Measurement $record): string => self::summariseDataMm($record?->data_mm)),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('label')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('user.email')
                    ->label('Owner')
                    ->placeholder('- pending -')
                    ->toggleable(),
                TextColumn::make('pending_client_phone')
                    ->label('Pending phone')
                    ->placeholder('-')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('source')
                    ->badge()
                    ->color('gray')
                    ->toggleable(),
                TextColumn::make('is_default')
                    ->label('Default')
                    ->state(fn (Measurement $record): ?string => $record->is_default ? 'Default' : null)
                    ->badge()
                    ->color('gray')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('days_unclaimed')
                    ->label('Unclaimed for')
                    ->state(fn (Measurement $record): ?string => $record->user_id === null && $record->created_at !== null
                        ? $record->created_at->diffForHumans(null, true)
                        : null
                    )
                    ->badge()
                    ->color('warning')
                    ->placeholder('-'),
                TextColumn::make('created_at')
                    ->since()
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                TernaryFilter::make('pending_only')
                    ->label('Pending only')
                    ->placeholder('All measurements')
                    ->trueLabel('Pending (no user yet)')
                    ->falseLabel('Owned (claimed)')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNull('user_id')->whereNotNull('pending_client_phone'),
                        false: fn (Builder $q) => $q->whereNotNull('user_id'),
                        blank: fn (Builder $q) => $q,
                    )
                    ->default(true),
            ])
            ->bulkActions([
                BulkAction::make('delete')
                    ->label('Delete (PII wipe)')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('This wipes the body-data PII and soft-deletes the row(s). The audit trail of "a measurement was attached" stays intact for any orders that reference these ids.')
                    ->action(function (Collection $records): void {
                        $service = app(MeasurementService::class);
                        $count = 0;
                        foreach ($records as $measurement) {
                            $service->delete($measurement);
                            $count++;
                        }
                        Notification::make()
                            ->title("Deleted {$count} measurement(s)")
                            ->success()
                            ->send();
                    }),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMeasurements::route('/'),
            'edit' => Pages\EditMeasurement::route('/{record}/edit'),
        ];
    }

    /**
     * Helper used by the EditMeasurement page's force-claim header action
     * and by the bulk-delete action. Throws a ValidationException via the
     * service when the target row isn't actually pending.
     *
     * @throws ValidationException
     */
    public static function forceClaim(Measurement $measurement, string $targetUserId): Measurement
    {
        $target = User::findOrFail($targetUserId);

        return app(MeasurementService::class)->claimByUserId($target, $measurement);
    }

    private static function summariseDataMm(mixed $dataMm): string
    {
        if (! is_array($dataMm)) {
            return '-';
        }
        $bust = $dataMm['upper_body']['bust'] ?? null;
        $waist = $dataMm['upper_body']['waist'] ?? null;
        $hips = $dataMm['lower_body']['hips'] ?? null;
        $height = $dataMm['vertical']['full_height'] ?? null;
        $parts = [];
        if ($bust !== null) {
            $parts[] = "Bust {$bust}mm";
        }
        if ($waist !== null) {
            $parts[] = "Waist {$waist}mm";
        }
        if ($hips !== null) {
            $parts[] = "Hips {$hips}mm";
        }
        if ($height !== null) {
            $parts[] = "Height {$height}mm";
        }

        return $parts === [] ? 'No core values' : implode(' · ', $parts);
    }
}
