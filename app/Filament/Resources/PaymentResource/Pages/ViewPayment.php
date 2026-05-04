<?php

declare(strict_types=1);

namespace App\Filament\Resources\PaymentResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Enums\PaymentProvider;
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

    private function doRefund(Payment $payment, string $reason): void
    {
        // Moolre has no API refund endpoint. Surface clear admin guidance
        // instead of letting the gateway-level "failed" silently no-op.
        if ($payment->provider === PaymentProvider::Moolre) {
            $payment->update(['refund_reason' => $reason]);

            $this->logAdminAction('payment.refund_attempted_moolre', $payment, [
                'reason' => $reason,
                'note' => 'Moolre is dashboard-only; admin must process manually.',
            ]);

            FilamentNotification::make()
                ->title('Moolre refund is dashboard-only')
                ->body('Use the "Open in Moolre dashboard" action to issue the refund manually, then mark this payment as manually verified from the Refunds list.')
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        try {
            $before = $payment->status;
            $refunded = app(PaymentService::class)->initiateRefund($payment);
            $payment->refresh();

            // PaymentService::initiateRefund returns the same payment unchanged
            // when the gateway rejects (Paystack 4xx, etc.); detect the no-op
            // by comparing the status-machine state.
            if ($refunded->status !== PaymentStatus::Refunded) {
                FilamentNotification::make()
                    ->title('Refund could not be issued')
                    ->body('The gateway rejected the refund. Check storage/logs/laravel.log for details, then try again or refund via the provider dashboard.')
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
