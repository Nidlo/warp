<?php

declare(strict_types=1);

namespace App\Filament\Resources\PayoutResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Enums\NotificationType;
use App\Enums\PayoutStatus;
use App\Filament\Resources\PayoutResource;
use App\Models\Payout;
use App\Services\Notification\NotificationService;
use App\Services\Payment\PayoutService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ViewPayout extends ViewRecord
{
    use LogsAdminActions;

    protected static string $resource = PayoutResource::class;

    protected function getHeaderActions(): array
    {
        /** @var Payout $payout */
        $payout = $this->getRecord();

        return [
            $this->retryAction($payout),
            $this->notifyDesignerAction($payout),
            $this->manualOverrideAction($payout),
        ];
    }

    private function retryAction(Payout $payout): Action
    {
        return Action::make('retry')
            ->label('Retry transfer')
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->visible(fn (): bool => $payout->status === PayoutStatus::Failed
                && Auth::user()?->can('retry', $payout) === true)
            ->form([
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('Gateway timed out — original error: …')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($payout): void {
                $this->doRetry($payout, $data['reason']);
            });
    }

    private function notifyDesignerAction(Payout $payout): Action
    {
        return Action::make('notify_designer')
            ->label('Send wallet-setup prompt')
            ->icon('heroicon-o-envelope')
            ->color('info')
            ->visible(fn (): bool => $payout->status === PayoutStatus::WalletPending
                && Auth::user()?->can('notifyDesigner', $payout) === true)
            ->requiresConfirmation()
            ->modalHeading('Notify designer to set up wallet')
            ->modalDescription('Sends an in-app notification + push (and SMS if dormant) prompting the designer to add a MoMo wallet so this payout can be released.')
            ->action(function () use ($payout): void {
                $this->doNotifyDesigner($payout);
            });
    }

    private function manualOverrideAction(Payout $payout): Action
    {
        return Action::make('manual_override')
            ->label('Manual override (paid off-platform)')
            ->icon('heroicon-o-check-badge')
            ->color('danger')
            ->visible(fn (): bool => $payout->status === PayoutStatus::Failed
                && Auth::user()?->can('override', $payout) === true)
            ->modalHeading('Mark as manually paid')
            ->modalDescription('Use ONLY when both gateways are down and you have completed the transfer via the provider dashboard or a banking app. This stamps the payout as success without calling the gateway.')
            ->form([
                TextInput::make('manual_reference')
                    ->label('Manual gateway reference')
                    ->placeholder('TXN-123456 or bank reference')
                    ->required()
                    ->minLength(3)
                    ->maxLength(120),
                Textarea::make('reason')
                    ->label('Reason / context')
                    ->placeholder('Both Moolre and Paystack were 5xx for 2h on 2026-05-04; transferred manually via Moolre dashboard at 14:22 GMT.')
                    ->required()
                    ->minLength(10)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($payout): void {
                $this->doManualOverride($payout, $data['manual_reference'], $data['reason']);
            });
    }

    private function doRetry(Payout $payout, string $reason): void
    {
        try {
            $previousStatus = $payout->status;
            $retried = app(PayoutService::class)->retryPayout($payout);
            $retried->refresh();

            $this->logAdminAction('payout.retried', $retried, [
                'reason' => $reason,
                'previous_status' => $previousStatus->value,
                'new_status' => $retried->status->value,
            ]);

            FilamentNotification::make()
                ->title('Retry initiated')
                ->body('Status is now '.$retried->status->value.'. Watch the payout list for the gateway response.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Payout retry failed', [
                'payout_id' => $payout->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not retry payout')
                ->body('Something went wrong. Check storage/logs/laravel.log and try again or contact engineering.')
                ->danger()
                ->send();
        }
    }

    private function doNotifyDesigner(Payout $payout): void
    {
        if ($payout->designer === null) {
            FilamentNotification::make()
                ->title('No designer linked to this payout')
                ->danger()
                ->send();

            return;
        }

        try {
            app(NotificationService::class)->send(
                user: $payout->designer,
                type: NotificationType::WalletSetupRequired,
                title: 'Add a wallet to receive your payout',
                body: 'You have an unclaimed payout. Open Settings → Wallet on Nidlo to add your MoMo number so we can transfer it.',
                data: ['payout_id' => $payout->id],
                actionUrl: '/wallet',
            );

            $this->logAdminAction('payout.wallet_prompt_sent', $payout, [
                'designer_id' => $payout->designer_id,
            ]);

            FilamentNotification::make()
                ->title('Designer notified')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Wallet-setup prompt dispatch failed', [
                'payout_id' => $payout->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not send notification')
                ->danger()
                ->send();
        }
    }

    private function doManualOverride(Payout $payout, string $manualReference, string $reason): void
    {
        try {
            $payout->update([
                'status' => PayoutStatus::Success,
                'provider_reference' => $manualReference,
                'transferred_at' => now(),
                'metadata' => array_merge($payout->metadata ?? [], [
                    'manual_override' => true,
                    'manual_override_reason' => $reason,
                    'manual_override_by' => Auth::id(),
                    'manual_override_at' => now()->toIso8601String(),
                ]),
            ]);

            $this->logAdminAction('payout.manually_overridden', $payout, [
                'reason' => $reason,
                'manual_reference' => $manualReference,
            ]);

            FilamentNotification::make()
                ->title('Payout marked as manually paid')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Manual payout override failed', [
                'payout_id' => $payout->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not mark as manually paid')
                ->body('Something went wrong. Please try again.')
                ->danger()
                ->send();
        }
    }
}
