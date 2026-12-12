<?php

declare(strict_types=1);

namespace App\Filament\Resources\PayoutResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Enums\NotificationType;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Filament\Resources\PayoutResource;
use App\Models\Payout;
use App\Models\PlatformAccount;
use App\Services\Notification\NotificationService;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PayoutService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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
            $this->refundToClientAction($payout),
            $this->notifyDesignerAction($payout),
            $this->manualOverrideAction($payout),
        ];
    }

    /**
     * Closes the cycle on a stuck payout by refunding the original
     * payment to the customer instead of trying to deliver to the
     * designer. Used when the gateway permanently cannot complete
     * the transfer (account inactive, invalid recipient, etc).
     * Reverses the wallet ledger so nothing stays "owed" anywhere.
     */
    private function refundToClientAction(Payout $payout): Action
    {
        return Action::make('refund_to_client')
            ->label('Refund to client instead')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->visible(fn (): bool => $payout->status === PayoutStatus::Failed
                && Auth::user()?->can('retry', $payout) === true)
            ->requiresConfirmation()
            ->modalHeading('Refund the customer instead of paying out')
            ->modalDescription('Use when the payout gateway is permanently unable to deliver (e.g. account inactive, invalid recipient). Reverses the designer\'s virtual wallet credit, claws back the platform fee, and refunds the customer via the original gateway. The payout row will be marked "refunded".')
            ->form([
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('Moolre Transfer API not activated for this account; designer notified; refunding client.')
                    ->required()
                    ->minLength(10)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($payout): void {
                $this->doRefundToClient($payout, $data['reason']);
            });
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
                    ->placeholder('Gateway timed out - original error: ...')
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
            // Through the service so a reversed payout's wallet credit is
            // taken back when it is marked paid.
            app(PayoutService::class)->markManuallyPaid(
                $payout,
                $manualReference,
                $reason,
                Auth::id() !== null ? (string) Auth::id() : null,
            );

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

    private function doRefundToClient(Payout $payout, string $reason): void
    {
        /** @var \App\Models\Payment|null $payment */
        $payment = $payout->payment;
        if ($payment === null) {
            FilamentNotification::make()
                ->title('No payment linked to this payout')
                ->danger()
                ->send();

            return;
        }

        /** @var \App\Models\User|null $designer */
        $designer = $payout->designer;
        if ($designer === null) {
            FilamentNotification::make()
                ->title('No designer linked to this payout')
                ->danger()
                ->send();

            return;
        }

        try {
            // Refund first. The ledger is reversed only once the payment is
            // confirmed refunded, so a failed or unconfirmed refund never
            // leaves the designer debited while the customer is unpaid.
            $payment->forceFill(['refund_reason' => $reason])->save();
            $refunded = app(PaymentService::class)->initiateRefund($payment);

            if ($refunded->status !== PaymentStatus::Refunded) {
                $processing = $refunded->refundIsProcessing();

                FilamentNotification::make()
                    ->title($processing ? 'Refund sent, outcome not confirmed' : 'Refund could not be issued')
                    ->body($processing
                        ? 'Confirm it on the payment page, then run this action again to reverse the wallet.'
                        : ($refunded->refundAttempt()['message'] ?? 'The gateway rejected the refund. Nothing was reversed.'))
                    ->status($processing ? 'warning' : 'danger')
                    ->send();

                return;
            }

            DB::transaction(function () use ($payout, $designer, $reason): void {
                // A failed payout reverse-deposited the net amount back into
                // the wallet; that money leaves now the customer is refunded.
                // forceWithdraw allows a negative balance for admin to
                // reconcile if the designer already drew against it.
                $designer->forceWithdraw($payout->net_amount, [
                    'type' => 'payout_refund_clawback',
                    'payout_id' => $payout->id,
                    'order_id' => $payout->order_id,
                    'reason' => $reason,
                ]);

                if ($payout->platform_fee > 0) {
                    PlatformAccount::resolve()->withdraw($payout->platform_fee, [
                        'type' => 'refund_clawback_platform_fee',
                        'payout_id' => $payout->id,
                        'order_id' => $payout->order_id,
                    ]);
                }

                $payout->update([
                    'status' => PayoutStatus::Refunded,
                    'metadata' => array_merge($payout->metadata ?? [], [
                        'refunded_to_client_at' => now()->toIso8601String(),
                        'refunded_to_client_by' => Auth::id(),
                        'refund_reason' => $reason,
                    ]),
                ]);
            });

            $this->logAdminAction('payout.refunded_to_client', $payout, [
                'reason' => $reason,
                'payment_id' => $payment->id,
                'net_amount' => $payout->net_amount,
            ]);

            FilamentNotification::make()
                ->title('Customer refunded')
                ->body('Refunded through the original gateway. Designer wallet and platform fee reversed.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Refund-to-client failed', [
                'payout_id' => $payout->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not refund customer')
                ->body('Something went wrong. Check the payment page before trying again.')
                ->danger()
                ->send();
        }
    }
}
