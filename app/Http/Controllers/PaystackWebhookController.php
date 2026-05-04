<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Payment\PaymentService;
use App\Services\Payment\PayoutService;
use App\Services\Payment\PaystackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaystackWebhookController extends Controller
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly PaymentService $paymentService,
        private readonly PayoutService $payoutService,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (! $request->isJson()) {
            Log::warning('Paystack webhook: non-JSON content-type rejected', [
                'ip' => $request->ip(),
                'content_type' => $request->header('Content-Type'),
            ]);

            return response()->json(['error' => 'Content-Type must be application/json'], 400);
        }

        $payload = $request->getContent();
        $signature = (string) $request->header('X-Paystack-Signature', '');

        if (! $this->paystack->verifyWebhookSignature($payload, $signature)) {
            Log::warning('Paystack webhook: invalid signature', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $event = $request->input('event');
        $data = $request->input('data', []);
        $reference = $data['reference'] ?? null;

        Log::info('Paystack webhook received', [
            'event' => $event,
            'reference' => $reference,
        ]);

        if (! $reference) {
            return response()->json(['error' => 'Missing reference'], 400);
        }

        try {
            match ($event) {
                'charge.success' => $this->paymentService->handlePaymentSuccess($reference, $data),
                'charge.failed' => $this->paymentService->handlePaymentFailed($reference, $data),
                'refund.processed' => $this->paymentService->handleRefundProcessed($reference, $data),
                'transfer.success' => $this->payoutService->markPayoutSuccess($reference, $data),
                'transfer.failed', 'transfer.reversed' => $this->payoutService->markPayoutFailed($reference, $data),
                default => Log::info('Paystack webhook: unhandled event', ['event' => $event]),
            };
        } catch (\Throwable $e) {
            // Always return 200 to prevent Paystack retries
            Log::error('Paystack webhook processing error', [
                'event' => $event,
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json(['status' => 'ok']);
    }
}
