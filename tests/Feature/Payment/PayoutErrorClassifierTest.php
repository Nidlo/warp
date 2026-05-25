<?php

declare(strict_types=1);

use App\Enums\PaymentProvider;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\PayoutErrorClassifier;

it('classifies Moolre AIN04 (Transfer API not activated) as permanent', function (): void {
    $response = GatewayResponse::failed(
        PaymentProvider::Moolre,
        'Authentication Error, API Access not activated.',
        ['code' => 'AIN04'],
    );

    expect(PayoutErrorClassifier::isPermanent($response))->toBeTrue();
});

it('classifies Paystack starter-business rejection as permanent', function (): void {
    $response = GatewayResponse::failed(
        PaymentProvider::Paystack,
        'You cannot initiate third party payouts as a starter business',
        ['code' => 'transfer_unavailable'],
    );

    expect(PayoutErrorClassifier::isPermanent($response))->toBeTrue();
});

it('classifies invalid-recipient errors as permanent', function (): void {
    $response = GatewayResponse::failed(
        PaymentProvider::Moolre,
        'Invalid recipient account number',
        ['code' => 'AIN10'],
    );

    expect(PayoutErrorClassifier::isPermanent($response))->toBeTrue();
});

it('classifies a generic 5xx / timeout as TRANSIENT (will retry)', function (): void {
    $response = GatewayResponse::failed(
        PaymentProvider::Moolre,
        'Connection timed out',
        ['code' => 'TIMEOUT'],
    );

    expect(PayoutErrorClassifier::isPermanent($response))->toBeFalse();
});

it('classifies a successful response as non-permanent', function (): void {
    $response = new GatewayResponse(
        success: true,
        message: 'ok',
        provider: PaymentProvider::Moolre,
        providerStatus: 'pending',
    );

    expect(PayoutErrorClassifier::isPermanent($response))->toBeFalse();
});

it('matches case-insensitively on both message and code', function (): void {
    $upper = GatewayResponse::failed(
        PaymentProvider::Moolre,
        'AIN04 - Account Not Activated',
        ['code' => 'ain04'],
    );

    expect(PayoutErrorClassifier::isPermanent($upper))->toBeTrue();
});
