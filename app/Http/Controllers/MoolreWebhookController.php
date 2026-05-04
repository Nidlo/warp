<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MoolreWebhookController extends Controller
{
    public function __construct(
        private readonly MoolreService $moolre,
        private readonly PaymentService $paymentService,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (! $request->isJson()) {
            Log::warning('Moolre webhook: non-JSON content-type rejected', [
                'ip' => $request->ip(),
                'content_type' => $request->header('Content-Type'),
            ]);

            return response()->json(['error' => 'Content-Type must be application/json'], 400);
        }

        $payload = $request->getContent();
        $data = $request->input('data', []);
        $secret = (string) ($data['secret'] ?? '');

        if (! $this->moolre->verifyWebhook($payload, $secret)) {
            Log::warning('Moolre webhook: invalid secret', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['error' => 'Invalid secret'], 401);
        }

        $txStatus = (int) ($data['txstatus'] ?? -1);
        $externalRef = $data['externalref'] ?? null;
        $code = $request->input('code', '');
        $message = $request->input('message', '');

        Log::info('Moolre webhook received', [
            'code' => $code,
            'message' => $message,
            'txstatus' => $txStatus,
            'externalref' => $externalRef,
            'transactionid' => $data['transactionid'] ?? null,
        ]);

        if (! $externalRef) {
            return response()->json(['error' => 'Missing external reference'], 400);
        }

        try {
            match ($txStatus) {
                1 => $this->paymentService->handlePaymentSuccess($externalRef, $data),
                2 => $this->paymentService->handlePaymentFailed($externalRef, $data),
                0 => Log::info('Moolre webhook: payment still pending', ['reference' => $externalRef]),
                default => Log::info('Moolre webhook: unhandled txstatus', [
                    'txstatus' => $txStatus,
                    'reference' => $externalRef,
                ]),
            };
        } catch (\Throwable $e) {
            Log::error('Moolre webhook processing error', [
                'reference' => $externalRef,
                'txstatus' => $txStatus,
                'error' => $e->getMessage(),
            ]);
        }

        // Always return 200 to prevent retries
        return response()->json(['status' => 'ok']);
    }
}
