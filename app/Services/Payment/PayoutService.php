<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\PayoutStatus;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PayoutService
{
    public function __construct(
        private readonly PaymentGatewayManager $gatewayManager,
        private readonly FeeService $feeService,
    ) {}

    /**
     * Process an instant payout to the designer after a successful payment.
     * Calculates fee, creates payout record, and initiates transfer.
     */
    public function processInstantPayout(Payment $payment): ?Payout
    {
        if (! config('fees.auto_payout', true)) {
            Log::info('Auto-payout disabled, skipping', ['payment_id' => $payment->id]);

            return null;
        }

        // Don't process if already paid out
        $existingPayout = Payout::where('payment_id', $payment->id)->first();
        if ($existingPayout !== null) {
            Log::info('Payout already exists for payment', [
                'payment_id' => $payment->id,
                'payout_id' => $existingPayout->id,
            ]);

            return $existingPayout;
        }

        $order = $payment->order;
        if ($order === null) {
            Log::error('Payout: order not found for payment', ['payment_id' => $payment->id]);

            return null;
        }

        $designer = $order->designer;
        if ($designer === null) {
            Log::error('Payout: designer not found for order', ['order_id' => $order->id]);

            return null;
        }

        // Calculate fee
        $feeData = $this->feeService->calculateFee($payment->amount, $designer->id);

        if ($feeData['net'] <= 0) {
            Log::warning('Payout: net amount is zero or negative', [
                'payment_id' => $payment->id,
                'gross' => $payment->amount,
                'fee' => $feeData['fee'],
            ]);

            return null;
        }

        // Get designer's phone and determine network
        $designerPhone = $designer->phone;
        if ($designerPhone === null || $designerPhone === '') {
            Log::error('Payout: designer has no phone number', ['designer_id' => $designer->id]);

            return null;
        }

        $network = $this->detectNetwork($designerPhone);
        $designerName = $designer->full_name ?? 'StitchHub Designer';

        $reference = $this->generatePayoutReference($order->id);

        // Create payout record
        $payout = Payout::create([
            'payment_id' => $payment->id,
            'designer_id' => $designer->id,
            'order_id' => $order->id,
            'gross_amount' => $payment->amount,
            'platform_fee' => $feeData['fee'],
            'fee_rate' => $feeData['rate'],
            'net_amount' => $feeData['net'],
            'provider' => $this->gatewayManager->primary()->provider(),
            'status' => PayoutStatus::Processing,
            'reference' => $reference,
            'recipient_phone' => $designerPhone,
            'recipient_network' => $network,
            'recipient_name' => $designerName,
        ]);

        // Initiate the transfer
        $response = $this->gatewayManager->initiateTransfer(
            reference: $reference,
            amountInPesewas: $feeData['net'],
            phone: $designerPhone,
            network: $network,
            name: $designerName,
            description: "StitchHub payout for order",
        );

        if ($response->success) {
            $payout->update([
                'provider' => $response->provider,
                'provider_reference' => $response->providerReference,
                'status' => PayoutStatus::Processing,
                'metadata' => ['transfer_response' => $response->data],
            ]);
        } else {
            Log::error('Payout transfer failed', [
                'payout_id' => $payout->id,
                'reference' => $reference,
                'provider' => $response->provider->value,
                'error' => $response->message,
            ]);

            $payout->update([
                'provider' => $response->provider,
                'status' => PayoutStatus::Failed,
                'metadata' => [
                    'transfer_error' => $response->message,
                    'transfer_data' => $response->data,
                ],
            ]);
        }

        return $payout->refresh();
    }

    /**
     * Mark a payout as successful (from webhook or status check).
     */
    public function markPayoutSuccess(string $reference, array $data = []): ?Payout
    {
        $payout = Payout::where('reference', $reference)->first();

        if ($payout === null) {
            Log::warning('Payout not found for reference', ['reference' => $reference]);

            return null;
        }

        if ($payout->isSuccess()) {
            return $payout;
        }

        $payout->update([
            'status' => PayoutStatus::Success,
            'transferred_at' => now(),
            'metadata' => array_merge($payout->metadata ?? [], ['success_data' => $data]),
        ]);

        return $payout->refresh();
    }

    /**
     * Mark a payout as failed (from webhook or status check).
     */
    public function markPayoutFailed(string $reference, array $data = []): ?Payout
    {
        $payout = Payout::where('reference', $reference)->first();

        if ($payout === null) {
            Log::warning('Payout not found for reference', ['reference' => $reference]);

            return null;
        }

        if ($payout->isFailed()) {
            return $payout;
        }

        $payout->update([
            'status' => PayoutStatus::Failed,
            'metadata' => array_merge($payout->metadata ?? [], ['failure_data' => $data]),
        ]);

        return $payout->refresh();
    }

    /**
     * Retry a failed payout.
     */
    public function retryPayout(Payout $payout): Payout
    {
        if (! $payout->isFailed()) {
            return $payout;
        }

        $newReference = $this->generatePayoutReference($payout->order_id);

        $payout->update([
            'reference' => $newReference,
            'status' => PayoutStatus::Processing,
            'metadata' => array_merge($payout->metadata ?? [], [
                'retried_at' => now()->toISOString(),
                'previous_reference' => $payout->reference,
            ]),
        ]);

        $response = $this->gatewayManager->initiateTransfer(
            reference: $newReference,
            amountInPesewas: $payout->net_amount,
            phone: $payout->recipient_phone,
            network: $payout->recipient_network ?? 'mtn',
            name: $payout->recipient_name ?? 'StitchHub Designer',
            description: "StitchHub payout retry",
        );

        if ($response->success) {
            $payout->update([
                'provider' => $response->provider,
                'provider_reference' => $response->providerReference,
                'metadata' => array_merge($payout->metadata ?? [], [
                    'retry_response' => $response->data,
                ]),
            ]);
        } else {
            $payout->update([
                'provider' => $response->provider,
                'status' => PayoutStatus::Failed,
                'metadata' => array_merge($payout->metadata ?? [], [
                    'retry_error' => $response->message,
                ]),
            ]);
        }

        return $payout->refresh();
    }

    /**
     * Detect MoMo network from phone number prefix.
     * Ghana: MTN (024/054/055/059), Telecel (020/050), AT (026/056/027/057).
     */
    private function detectNetwork(string $phone): string
    {
        // Normalize to local format
        $local = $phone;
        if (str_starts_with($phone, '+233')) {
            $local = '0' . substr($phone, 4);
        } elseif (str_starts_with($phone, '233')) {
            $local = '0' . substr($phone, 3);
        }

        $prefix = substr($local, 0, 3);

        return match (true) {
            in_array($prefix, ['024', '054', '055', '059'], true) => 'mtn',
            in_array($prefix, ['020', '050'], true) => 'vodafone',
            in_array($prefix, ['026', '056', '027', '057'], true) => 'airteltigo',
            default => 'mtn', // safe default
        };
    }

    private function generatePayoutReference(string $orderId): string
    {
        $shortId = substr($orderId, 0, 8);

        return 'PAYOUT-' . $shortId . '-' . time();
    }
}
