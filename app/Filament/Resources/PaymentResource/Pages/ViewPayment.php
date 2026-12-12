<?php

declare(strict_types=1);

namespace App\Filament\Resources\PaymentResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Enums\PaymentStatus;
use App\Filament\Resources\PaymentResource;
use App\Models\Payment;
use App\Services\Payment\PaymentService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ViewPayment extends ViewRecord
{
    use LogsAdminActions;

    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        /** @var Payment $payment */
        $payment = $this->getRecord();

        return [
            $this->refundAction($payment),
            $this->confirmRefundSentAction($payment),
            $this->refundNotSentAction($payment),
            $this->openInProviderDashboardAction($payment),
            $this->investigateReplayAction($payment),
        ];
    }

    private function refundAction(Payment $payment): Action
    {
        return Action::make('refund')
            ->label('Issue refund')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            ->visible(fn (): bool => $payment->status === PaymentStatus::Success
                && ! $payment->refundIsProcessing()
                && Auth::user()?->can('refund', $payment) === true)
            ->form([
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('Why is this payment being refunded?')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($payment): void {
                $this->doRefund($payment, $data['reason']);
            });
    }

    private function openInProviderDashboardAction(Payment $payment): Action
    {
        $template = config('admin.provider_dashboard_urls.'.$payment->provider->value);
        $url = is_string($template)
            ? str_replace(':reference', $payment->provider_reference ?? $payment->reference, $template)
            : null;

        return Action::make('open_in_provider')
            ->label('Open in '.ucfirst($payment->provider->value).' dashboard')
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->color('gray')
            ->url($url)
            ->openUrlInNewTab()
            ->visible(fn (): bool => $url !== null);
    }

    private function investigateReplayAction(Payment $payment): Action
    {
        $applied = (array) ($payment->metadata['applied_event_ids'] ?? []);

        return Action::make('investigate_replay')
            ->label('Investigate replay ('.count($applied).')')
            ->icon('heroicon-o-magnifying-glass')
            ->color('danger')
            ->visible(fn (): bool => count($applied) > 1)
            ->modalHeading('Webhook event replay detected')
            ->modalDescription('More than one webhook event id has been applied to this payment. The status-machine prevents duplicate credits but you should reconcile against the gateway dashboard.')
            ->modalContent(fn () => view('filament.admin.replay-events', ['events' => $applied]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    private function confirmRefundSentAction(Payment $payment): Action
    {
        return Action::make('confirm_refund_sent')
            ->label('Refund reached the payer')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (): bool => $payment->refundIsProcessing()
                && Auth::user()?->can('refund', $payment) === true)
            ->requiresConfirmation()
            ->modalDescription('Confirm in the gateway dashboard that the refund transfer completed. The payment is then marked refunded.')
            ->action(function () use ($payment): void {
                app(PaymentService::class)->confirmRefundSent($payment);
                $this->logAdminAction('payment.refund_confirmed', $payment, [
                    'reference' => $payment->refundAttempt()['reference'] ?? null,
                ]);

                FilamentNotification::make()->title('Payment marked refunded')->success()->send();
            });
    }

    private function refundNotSentAction(Payment $payment): Action
    {
        return Action::make('refund_not_sent')
            ->label('Refund did not go through')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (): bool => $payment->refundIsProcessing()
                && Auth::user()?->can('refund', $payment) === true)
            ->requiresConfirmation()
            ->modalDescription('Confirm in the gateway dashboard that no refund transfer was made. A new refund can then be issued.')
            ->action(function () use ($payment): void {
                app(PaymentService::class)->markRefundNotSent($payment);
                $this->logAdminAction('payment.refund_not_sent', $payment, [
                    'reference' => $payment->refundAttempt()['reference'] ?? null,
                ]);

                FilamentNotification::make()->title('Refund marked as not sent')->success()->send();
            });
    }

    private function doRefund(Payment $payment, string $reason): void
    {
        try {
            $before = $payment->status;
            $refunded = app(PaymentService::class)->initiateRefund($payment);

            if ($refunded->refundIsProcessing()) {
                $payment->update(['refund_reason' => $reason]);
                $this->logAdminAction('payment.refund_processing', $payment, ['reason' => $reason]);

                FilamentNotification::make()
                    ->title('Refund sent, outcome not confirmed')
                    ->body('Check the gateway dashboard, then use "Refund reached the payer" or "Refund did not go through".')
                    ->warning()
                    ->persistent()
                    ->send();

                return;
            }

            if ($refunded->status !== PaymentStatus::Refunded) {
                FilamentNotification::make()
                    ->title('Refund could not be issued')
                    ->body($refunded->refundAttempt()['message'] ?? 'The gateway rejected the refund. Try again or refund from the provider dashboard.')
                    ->danger()
                    ->send();

                return;
            }

            $payment->update(['refund_reason' => $reason]);

            $this->logAdminAction('payment.refunded', $payment, [
                'reason' => $reason,
                'previous_status' => $before->value,
                'gateway_reference' => $payment->provider_reference,
            ]);

            FilamentNotification::make()
                ->title('Refund issued')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Refund action failed', [
                'payment_id' => $payment->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not issue refund')
                ->body('Something went wrong. Please try again or contact engineering.')
                ->danger()
                ->send();
        }
    }
}
