<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\PaymentProvider;
use Illuminate\Support\Facades\Log;

/**
 * Manages multiple payment gateways with primary/fallback selection.
 * Moolre is the primary gateway; Paystack is the fallback.
 */
class PaymentGatewayManager
{
    /** @var array<string, PaymentGateway> */
    private array $gateways = [];

    private PaymentProvider $primary;

    public function __construct(
        private readonly MoolreService $moolre,
        private readonly PaystackService $paystack,
    ) {
        $this->gateways = [
            PaymentProvider::Moolre->value => $this->moolre,
            PaymentProvider::Paystack->value => $this->paystack,
        ];
        $this->primary = PaymentProvider::Moolre;
    }

    /**
     * Get the primary gateway.
     */
    public function primary(): PaymentGateway
    {
        return $this->gateways[$this->primary->value];
    }

    public function primaryProvider(): PaymentProvider
    {
        return $this->primary;
    }

    /**
     * Get the fallback gateway.
     */
    public function fallback(): PaymentGateway
    {
        return $this->paystack;
    }

    /**
     * Get a specific gateway by provider.
     */
    public function gateway(PaymentProvider $provider): PaymentGateway
    {
        return $this->gateways[$provider->value];
    }

    /**
     * Initialize a payment using the primary gateway, falling back if it fails.
     */
    public function initializePayment(PaymentInitiationData $data): GatewayResponse
    {
        $primary = $this->primary();

        $response = $primary->initializePayment($data);

        // If primary succeeded or returned OTP requirement, use it
        if ($response->success) {
            return $response;
        }

        // Primary failed - try fallback (only if primary is not Paystack already)
        if ($this->primary !== PaymentProvider::Paystack) {
            Log::info('Primary gateway failed, falling back to Paystack', [
                'reference' => $data->reference,
                'primary_error' => $response->message,
            ]);

            return $this->fallback()->initializePayment($data);
        }

        return $response;
    }

    /**
     * Check payment status using the gateway that processed the payment.
     */
    public function checkStatus(PaymentProvider $provider, string $reference): GatewayResponse
    {
        return $this->gateway($provider)->checkStatus($reference);
    }

    /**
     * Initiate a refund using the gateway that processed the payment.
     */
    public function initiateRefund(PaymentProvider $provider, string $reference, ?int $amountInPesewas = null): GatewayResponse
    {
        return $this->gateway($provider)->initiateRefund($reference, $amountInPesewas);
    }

    /**
     * Initiate a transfer/payout via a SPECIFIC gateway, no fallback.
     * Payouts must use the same gateway that took the original
     * deposit - the money is sitting in that gateway's wallet and
     * mixing providers creates a reconciliation mess (Paystack would
     * be asked to pay out money it doesn't hold).
     */
    public function transferFor(
        PaymentProvider $provider,
        string $reference,
        int $amountInPesewas,
        string $phone,
        string $network,
        string $name,
        string $description = '',
    ): GatewayResponse {
        return $this->gateway($provider)->initiateTransfer(
            $reference, $amountInPesewas, $phone, $network, $name, $description,
        );
    }

    /**
     * Initiate a transfer using the primary gateway with auto-fallback.
     *
     * @deprecated Payouts should call transferFor() with the original
     *             payment's provider. Kept for any non-payout callers
     *             that don't have a specific gateway to target.
     */
    public function initiateTransfer(
        string $reference,
        int $amountInPesewas,
        string $phone,
        string $network,
        string $name,
        string $description = '',
    ): GatewayResponse {
        $primary = $this->primary();

        $response = $primary->initiateTransfer(
            $reference, $amountInPesewas, $phone, $network, $name, $description,
        );

        if ($response->success) {
            return $response;
        }

        if ($this->primary !== PaymentProvider::Paystack) {
            Log::info('Primary transfer failed, falling back to Paystack', [
                'reference' => $reference,
                'primary_error' => $response->message,
            ]);

            return $this->fallback()->initiateTransfer(
                $reference, $amountInPesewas, $phone, $network, $name, $description,
            );
        }

        return $response;
    }
}
