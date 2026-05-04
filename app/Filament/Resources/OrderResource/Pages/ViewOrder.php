<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Services\Payment\PaymentService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ViewOrder extends ViewRecord
{
    use LogsAdminActions;

    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        /** @var Order $order */
        $order = $this->getRecord();

        return [
            $this->emergencyEditStatusAction($order),
            $this->refundWithClawbackAction($order),
        ];
    }

    private function emergencyEditStatusAction(Order $order): Action
    {
        return Action::make('emergency_edit_status')
            ->label('Emergency edit status')
            ->icon('heroicon-o-shield-exclamation')
            ->color('danger')
            ->visible(fn (): bool => Auth::user()?->can('emergencyEdit', $order) === true)
            ->requiresConfirmation()
            ->modalHeading('Emergency status edit (super-admin)')
            ->modalDescription('Bypasses the OrderService state-machine. Use ONLY for stuck orders where the normal designer/client flow can\'t run. Audit-logged with reason.')
            ->form([
                Select::make('to_status')
                    ->label('New status')
                    ->options(collect(OrderStatus::cases())->mapWithKeys(fn (OrderStatus $s) => [$s->value => ucfirst(str_replace('_', ' ', $s->value))])->toArray())
                    ->required(),
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('e.g. designer device offline 7d, client confirmed delivery via support call.')
                    ->required()
                    ->minLength(10)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($order): void {
                $this->doEmergencyEditStatus($order, OrderStatus::from($data['to_status']), $data['reason']);
            });
    }

    private function refundWithClawbackAction(Order $order): Action
    {
        return Action::make('refund_with_clawback')
            ->label('Refund + clawback')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->visible(fn (): bool => Auth::user()?->can('refund', $order) === true)
            ->requiresConfirmation()
            ->modalHeading('Refund client + claw back from designer wallet')
            ->modalDescription('Issues refund(s) on every successful payment for this order AND debits the designer\'s virtual wallet for any successful payouts. Super-admin only.')
            ->form([
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('e.g. dispute resolved in client favour; partial delivery; quality issue.')
                    ->required()
                    ->minLength(10)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($order): void {
                $this->doRefundWithClawback($order, $data['reason']);
            });
    }

    private function doEmergencyEditStatus(Order $order, OrderStatus $toStatus, string $reason): void
    {
        try {
            $fromStatus = $order->status;

            DB::transaction(function () use ($order, $fromStatus, $toStatus, $reason): void {
                $order->update(['status' => $toStatus]);

                // Append an OrderUpdate row so the timeline reflects the
                // admin's intervention; updated_by carries the admin actor.
                $order->updates()->create([
                    'from_status' => $fromStatus,
                    'to_status' => $toStatus,
                    'notes' => "[ADMIN OVERRIDE] {$reason}",
                    'updated_by' => Auth::id(),
                ]);
            });

            $this->logAdminAction('order.emergency_edit', $order, [
                'from_status' => $fromStatus->value,
                'to_status' => $toStatus->value,
                'reason' => $reason,
            ]);

            FilamentNotification::make()
                ->title('Status updated (emergency override)')
                ->body("From {$fromStatus->value} to {$toStatus->value}.")
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Order emergency edit failed', [
                'order_id' => $order->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not update status')
                ->body('No changes saved (transaction rolled back).')
                ->danger()
                ->send();
        }
    }

    private function doRefundWithClawback(Order $order, string $reason): void
    {
        try {
            $paymentService = app(PaymentService::class);
            $refundedPayments = 0;
            $refundFailures = 0;
            $clawbackTotalPesewas = 0;
            $clawbackPayouts = 0;

            DB::transaction(function () use ($order, $paymentService, $reason, &$refundedPayments, &$refundFailures, &$clawbackTotalPesewas, &$clawbackPayouts): void {
                // 1) Refund every successful payment.
                $successPayments = $order->payments()
                    ->where('status', PaymentStatus::Success->value)
                    ->get();

                foreach ($successPayments as $payment) {
                    /** @var Payment $payment */
                    try {
                        $payment->forceFill(['refund_reason' => $reason])->save();
                        $paymentService->initiateRefund($payment);
                        $refundedPayments++;
                    } catch (Throwable $e) {
                        $refundFailures++;
                        Log::warning('Refund failed during refund-with-clawback', [
                            'order_id' => $order->id,
                            'payment_id' => $payment->id,
                            'exception' => $e->getMessage(),
                        ]);
                    }
                }

                // 2) Claw back from designer wallet for every successful payout.
                $successPayouts = $order->payouts()
                    ->where('status', PayoutStatus::Success->value)
                    ->get();

                foreach ($successPayouts as $payout) {
                    /** @var Payout $payout */
                    $designer = $payout->designer;
                    if ($designer === null) {
                        continue;
                    }

                    // forceWithdraw bypasses balance check — clawback must
                    // succeed even if the designer has already withdrawn the
                    // payout to their MoMo. The wallet ledger goes negative
                    // until reconciled.
                    $designer->forceWithdraw($payout->net_amount, [
                        'type' => 'payout_clawback',
                        'payout_id' => $payout->id,
                        'order_id' => $order->id,
                        'reason' => $reason,
                    ]);

                    $clawbackTotalPesewas += $payout->net_amount;
                    $clawbackPayouts++;
                }
            });

            $this->logAdminAction('order.refund_with_clawback', $order, [
                'reason' => $reason,
                'refunded_payments' => $refundedPayments,
                'refund_failures' => $refundFailures,
                'clawback_payouts' => $clawbackPayouts,
                'clawback_total_pesewas' => $clawbackTotalPesewas,
            ]);

            FilamentNotification::make()
                ->title('Refund + clawback issued')
                ->body("Refunded {$refundedPayments} payment(s); clawed back from {$clawbackPayouts} payout(s).".($refundFailures > 0 ? " {$refundFailures} refund failure(s) — see logs." : ''))
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Order refund-with-clawback failed', [
                'order_id' => $order->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not refund + claw back')
                ->body('No changes saved (transaction rolled back).')
                ->danger()
                ->send();
        }
    }
}
