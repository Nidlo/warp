<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Enums\DisputeStatus;
use App\Enums\OrderStatus;
use App\Filament\Resources\DisputeResource;
use App\Filament\Resources\OrderResource;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\User;
use App\Services\Dispute\DisputeService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
            $this->openDisputeAction($order),
        ];
    }

    private function openDisputeAction(Order $order): Action
    {
        return Action::make('open_dispute')
            ->label('Open dispute')
            ->icon('heroicon-o-scale')
            ->color('warning')
            ->visible(fn (): bool => Auth::user()?->can('openDispute', Dispute::class) === true
                && ! $order->disputes()->whereIn('status', [DisputeStatus::Open, DisputeStatus::Investigating])->exists())
            ->modalDescription('Records a dispute raised by the client or designer (for example through support) so it can be investigated and resolved from the Disputes list.')
            ->form([
                Textarea::make('reason')
                    ->label('What is disputed')
                    ->required()
                    ->minLength(10)
                    ->maxLength(2000),
            ])
            ->action(function (array $data) use ($order): void {
                /** @var User $admin */
                $admin = Auth::user();
                $dispute = app(DisputeService::class)->openDispute($order, $admin, $data['reason']);

                FilamentNotification::make()
                    ->title('Dispute opened')
                    ->success()
                    ->actions([
                        \Filament\Notifications\Actions\Action::make('view')
                            ->label('View dispute')
                            ->url(DisputeResource::getUrl('view', ['record' => $dispute])),
                    ])
                    ->send();
            });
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
            ->modalDescription('Refunds the client and takes the designer\'s share back for every refund the gateway confirms. Leave the amount empty to refund everything paid. Run it again after a pending refund is confirmed to finish the clawback.')
            ->form([
                TextInput::make('amount_ghs')
                    ->label('Amount to refund (GHS, optional)')
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01),
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('e.g. dispute resolved in client favour; partial delivery; quality issue.')
                    ->required()
                    ->minLength(10)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($order): void {
                $amount = isset($data['amount_ghs']) && $data['amount_ghs'] !== ''
                    ? (int) round(((float) $data['amount_ghs']) * 100)
                    : null;
                $this->doRefundWithClawback($order, $data['reason'], $amount);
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

    private function doRefundWithClawback(Order $order, string $reason, ?int $amountPesewas = null): void
    {
        try {
            $result = app(\App\Services\Order\OrderRefundClawbackService::class)->execute($order, $reason, $amountPesewas);

            $refundedPayments = $result['refunded_payments'];
            $refundsPending = $result['refunds_pending'];
            $refundFailures = $result['refund_failures'];
            $clawbackPayouts = $result['clawback_payouts'];
            $clawbackTotalPesewas = $result['clawback_total_pesewas'];

            $this->logAdminAction('order.refund_with_clawback', $order, [
                'reason' => $reason,
                'amount_pesewas' => $amountPesewas,
                'refunded_payments' => $refundedPayments,
                'refunds_pending' => $refundsPending,
                'refund_failures' => $refundFailures,
                'clawback_payouts' => $clawbackPayouts,
                'clawback_total_pesewas' => $clawbackTotalPesewas,
            ]);

            FilamentNotification::make()
                ->title('Refund + clawback run')
                ->body("Refunded {$refundedPayments} payment(s); clawed back from {$clawbackPayouts} payout(s)."
                    .($refundsPending > 0 ? " {$refundsPending} refund(s) awaiting confirmation." : '')
                    .($refundFailures > 0 ? " {$refundFailures} refund(s) failed; see the payment pages." : ''))
                ->status($refundFailures > 0 || $refundsPending > 0 ? 'warning' : 'success')
                ->send();
        } catch (Throwable $e) {
            Log::error('Order refund-with-clawback failed', [
                'order_id' => $order->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not refund + claw back')
                ->body('Something went wrong. Check the order\'s payment pages before trying again.')
                ->danger()
                ->send();
        }
    }
}
