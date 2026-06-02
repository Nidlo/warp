<?php

declare(strict_types=1);

namespace App\Filament\Resources\MeasurementResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\MeasurementResource;
use App\Models\Measurement;
use App\Models\User;
use App\Services\Measurement\MeasurementService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditMeasurement extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = MeasurementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->forceClaimAction(),
            DeleteAction::make()
                ->label('Delete (PII wipe)')
                ->using(function (Measurement $record): bool {
                    // Route deletion through MeasurementService so the
                    // PII-wipe + default-reassignment + photo-cleanup
                    // path stays in one place. (Q-11)
                    return app(MeasurementService::class)->delete($record);
                }),
        ];
    }

    private function forceClaimAction(): Action
    {
        return Action::make('force_claim')
            ->label('Force-claim to user...')
            ->icon('heroicon-o-arrow-right-on-rectangle')
            ->color('warning')
            ->visible(fn (Measurement $record): bool => $record->user_id === null)
            ->requiresConfirmation()
            ->modalHeading('Force-claim this measurement to a user')
            ->modalDescription("Use this when a designer typed the wrong phone for a walk-in client. The measurement's user_id is set to the chosen user, pending_client_phone is cleared, and it appears in that user's Body Vault. Irreversible from the panel without manual SQL - verify the target.")
            ->form([
                Select::make('user_id')
                    ->label('Target user')
                    ->required()
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => User::query()
                        ->where(function ($q) use ($search) {
                            // Inc 1D encrypted phone + email. Substring
                            // search is gone; exact-match by E.164 phone
                            // or full email, else fall back to name.
                            $lookup = app(\App\Services\Security\PiiLookupService::class);
                            $trimmed = trim($search);

                            if ($trimmed !== '' && str_starts_with($trimmed, '+')) {
                                $q->orWhere('phone_hash', $lookup->forPhone($trimmed));
                            }
                            if (filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false) {
                                $q->orWhere('email_hash', $lookup->forEmail(mb_strtolower($trimmed)));
                            }
                            $q->orWhere('first_name', 'ilike', "%{$search}%")
                                ->orWhere('last_name', 'ilike', "%{$search}%");
                        })
                        ->limit(20)
                        ->get()
                        ->mapWithKeys(fn (User $u): array => [
                            $u->id => sprintf(
                                '%s - %s',
                                $u->getFilamentName(),
                                $u->phone ?? $u->email ?? '(no contact)',
                            ),
                        ])
                        ->all()
                    )
                    ->getOptionLabelUsing(function ($value): ?string {
                        $u = User::find($value);

                        return $u ? sprintf('%s - %s', $u->getFilamentName(), $u->phone ?? $u->email ?? '(no contact)') : null;
                    }),
            ])
            ->action(function (Measurement $record, array $data): void {
                try {
                    MeasurementResource::forceClaim($record, (string) $data['user_id']);
                    $this->logAdminAction('measurement.force_claimed', $record, [
                        'target_user_id' => $data['user_id'],
                    ]);
                    Notification::make()
                        ->title('Measurement claimed')
                        ->body('Force-claim succeeded; the row now belongs to the chosen user.')
                        ->success()
                        ->send();
                    $this->redirect(MeasurementResource::getUrl('edit', ['record' => $record->refresh()]));
                } catch (ValidationException $e) {
                    Notification::make()
                        ->title('Force-claim failed')
                        ->body(collect($e->errors())->flatten()->implode(' '))
                        ->danger()
                        ->send();
                }
            });
    }

    protected function afterSave(): void
    {
        /** @var Measurement $record */
        $record = $this->record;

        $this->logAdminAction('measurement.edited', $record, [
            'label' => $record->label,
            'pending_client_phone' => $record->pending_client_phone,
        ]);
    }
}
