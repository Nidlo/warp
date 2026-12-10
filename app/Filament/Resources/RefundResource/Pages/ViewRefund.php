<?php

declare(strict_types=1);

namespace App\Filament\Resources\RefundResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\RefundResource;
use App\Models\Payment;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ViewRefund extends ViewRecord
{
    use LogsAdminActions;

    protected static string $resource = RefundResource::class;

    protected function getHeaderActions(): array
    {
        /** @var Payment $refund */
        $refund = $this->getRecord();

        return [
            $this->markVerifiedAction($refund),
        ];
    }

    private function markVerifiedAction(Payment $refund): Action
    {
        $alreadyVerified = (bool) ($refund->metadata['manually_verified'] ?? false);

        return Action::make('mark_verified')
            ->label($alreadyVerified ? 'Verification logged' : 'Mark manually verified')
            ->icon('heroicon-o-check-badge')
            ->color($alreadyVerified ? 'gray' : 'success')
            ->disabled(fn (): bool => $alreadyVerified)
            ->visible(fn (): bool => Auth::user()?->can('reconcile', $refund) === true
                || Auth::user()?->can('refund.issue') === true)
            ->form([
                Textarea::make('note')
                    ->label('Verification note')
                    ->placeholder('Confirmed in Moolre dashboard at 10:23 GMT, transaction ABC123...')
                    ->required()
                    ->minLength(10)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($refund): void {
                $this->doMarkVerified($refund, $data['note']);
            });
    }

    private function doMarkVerified(Payment $refund, string $note): void
    {
        try {
            $refund->update([
                'metadata' => array_merge($refund->metadata ?? [], [
                    'manually_verified' => true,
                    'manual_verification_note' => $note,
                    'manually_verified_by' => Auth::id(),
                    'manually_verified_at' => now()->toIso8601String(),
                ]),
            ]);

            $this->logAdminAction('refund.manually_verified', $refund, [
                'note' => $note,
                'provider' => $refund->provider->value,
            ]);

            FilamentNotification::make()
                ->title('Refund marked as verified')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Manual refund verification failed', [
                'payment_id' => $refund->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not mark as verified')
                ->body('Something went wrong. Please try again or contact engineering.')
                ->danger()
                ->send();
        }
    }
}
