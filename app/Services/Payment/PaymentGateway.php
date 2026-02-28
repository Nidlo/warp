<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\PaymentProvider;

/**
 * Contract for payment gateway implementations.
 * Both MoolreService and PaystackService implement this.
 */
interface PaymentGateway
{
    /**
     * Get the provider identifier.
     */
    public function provider(): PaymentProvider;

    /**
     * Initialize a payment transaction.
     * For MoMo: triggers USSD prompt on the user's phone.
     * For Card: returns authorization URL for redirect.
     */
    public function initializePayment(PaymentInitiationData $data): GatewayResponse;

    /**
     * Check the status of a payment by reference.
     */
    public function checkStatus(string $reference): GatewayResponse;

    /**
     * Initiate a refund for a transaction.
     *
     * @param  int|null  $amountInPesewas  Partial refund amount (null = full)
     */
    public function initiateRefund(string $reference, ?int $amountInPesewas = null): GatewayResponse;

    /**
     * Verify that a webhook request is authentic.
     */
    public function verifyWebhook(string $payload, string $signature): bool;

    /**
     * Whether this gateway supports the given payment method.
     */
    public function supportsMethod(string $method): bool;

    /**
     * Transfer/disburse funds to a recipient (designer payout).
     *
     * @param  string  $reference  Unique payout reference
     * @param  int  $amountInPesewas  Amount to transfer
     * @param  string  $phone  Recipient phone number
     * @param  string  $network  Network code (mtn, vodafone, airteltigo)
     * @param  string  $name  Recipient name
     * @param  string  $description  Transfer narration
     */
    public function initiateTransfer(
        string $reference,
        int $amountInPesewas,
        string $phone,
        string $network,
        string $name,
        string $description = '',
    ): GatewayResponse;
}
