<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\PaymentStatus;
use App\Events\PaymentStatusChanged;
use App\Services\Payment\PayoutService;
use Illuminate\Support\Facades\Log;

class ProcessInstantPayout
{
    public function __construct(
        private readonly PayoutService $payoutService,
    ) {}

    public function handle(PaymentStatusChanged $event): void
    {
        $payment = $event->payment;

        // Only process payouts for successful payments
        if ($payment->status !== PaymentStatus::Success) {
            return;
        }

        try {
            $this->payoutService->processInstantPayout($payment);
        } catch (\Throwable $e) {
            // Log but don't throw — payment success should not be blocked by payout failure
            Log::error('Instant payout processing failed', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }
}
