<?php

declare(strict_types=1);

use App\Enums\PaymentProvider;
use App\Services\Payment\MoolreService;
use Illuminate\Support\Facades\Http;

/**
 * Pins the exact JSON body Moolre's /open/transact/transfer receives.
 * Live testing showed Moolre returns an opaque AIN04 "API Access not
 * activated" error when the body doesn't match this contract:
 *   - field is `receiver`, NOT `recipient`
 *   - `type` and `channel` are strings, not integers
 *   - `sublistid` and `reference` must be present (empty allowed)
 *   - phone must be local `0xxxxxxxxx`, never `233xxxxxxxxx`
 */
beforeEach(function (): void {
    config([
        'moolre.api_user' => 'test-user',
        'moolre.public_key' => 'test-public',
        'moolre.secret_key' => 'test-secret',
        'moolre.account_number' => '10800606069738',
        'moolre.base_url' => 'https://api.moolre.com',
    ]);
});

it('sends the exact payload shape Moolre expects on initiateTransfer', function (): void {
    Http::fake([
        'api.moolre.com/open/transact/transfer' => Http::response([
            'status' => 1,
            'code' => 'OBGH01',
            'message' => 'Pay out Successful',
            'data' => '47862970',
        ], 200),
    ]);

    $moolre = new MoolreService(
        baseUrl: 'https://api.moolre.com',
        apiUser: 'test-user',
        publicKey: 'test-public',
        secretKey: 'test-secret',
        accountNumber: '10800606069738',
    );

    $result = $moolre->initiateTransfer(
        reference: 'NIDLO-test-1',
        amountInPesewas: 1000, // GHS 10.00
        phone: '+233557560032',
        network: 'mtn',
        name: 'SOLOMON NII AMU DARKU',
        description: 'Nidlo payout for order',
    );

    expect($result->success)->toBeTrue();
    expect($result->provider)->toBe(PaymentProvider::Moolre);

    Http::assertSent(function ($request) {
        // Headers: secret key path (X-API-KEY, not X-API-PUBKEY).
        if (! $request->hasHeader('X-API-USER', 'test-user')) {
            return false;
        }
        if (! $request->hasHeader('X-API-KEY', 'test-secret')) {
            return false;
        }
        if ($request->hasHeader('X-API-PUBKEY')) {
            return false;
        }

        $body = $request->data();

        // Exact field set + values (excluding mutable ones).
        return $body['type'] === '1'
            && $body['channel'] === '1'                  // MTN transfer code
            && $body['currency'] === 'GHS'
            && $body['amount'] === '10.00'               // pesewas → GHS decimal
            && $body['receiver'] === '0557560032'         // local format, NOT 233
            && $body['sublistid'] === ''
            && $body['externalref'] === 'NIDLO-test-1'
            // Hardcoded "Nidlo Payment" so the recipient's MoMo SMS
            // always shows the brand line, never internal descriptions.
            && $body['reference'] === 'Nidlo Payment'
            && $body['accountnumber'] === '10800606069738'
            && ! array_key_exists('recipient', $body)     // old field name removed
            && ! array_key_exists('recipientname', $body);
    });
});

it('maps data.txstatus into providerStatus so PayoutService can finalize inline', function (): void {
    Http::fake([
        'api.moolre.com/open/transact/transfer' => Http::response([
            'status' => '1',
            'code' => 'OBGH01',
            'message' => ['Pay out Successful'],
            'data' => [
                'txstatus' => 1, // Moolre confirmed delivery
                'transactionid' => '47864853',
                'receiver' => '0557560032',
                'amount' => '5.00',
            ],
        ], 200),
    ]);

    $moolre = new MoolreService(
        baseUrl: 'https://api.moolre.com',
        apiUser: 'u', publicKey: 'p', secretKey: 's', accountNumber: 'acct',
    );

    $result = $moolre->initiateTransfer(
        reference: 'r', amountInPesewas: 500,
        phone: '0557560032', network: 'mtn', name: 'TEST',
    );

    // providerStatus must reflect Moolre's txstatus, not be a hardcoded
    // "pending" - otherwise the caller leaves the payout row stuck in
    // Processing forever (the webhook never arrives in localhost dev).
    expect($result->success)->toBeTrue();
    expect($result->providerStatus)->toBe('success');
});

it('reports providerStatus="pending" when Moolre accepts but txstatus is 0', function (): void {
    Http::fake([
        'api.moolre.com/open/transact/transfer' => Http::response([
            'status' => '1',
            'code' => 'OBGH01',
            'message' => 'Queued',
            'data' => [
                'txstatus' => 0, // accepted but not yet delivered
                'transactionid' => '9999',
            ],
        ], 200),
    ]);

    $moolre = new MoolreService(
        baseUrl: 'https://api.moolre.com',
        apiUser: 'u', publicKey: 'p', secretKey: 's', accountNumber: 'acct',
    );

    $result = $moolre->initiateTransfer(
        reference: 'r', amountInPesewas: 500,
        phone: '0557560032', network: 'mtn', name: 'TEST',
    );

    expect($result->success)->toBeTrue();
    expect($result->providerStatus)->toBe('pending');
});

it('parses success when Moolre returns string status "1" + array message (live response shape)', function (): void {
    Http::fake([
        'api.moolre.com/open/transact/transfer' => Http::response([
            'status' => '1',
            'code' => 'OBGH01',
            'message' => [
                'Pay out Successful',
                'Click close to view transactions.',
            ],
            'data' => [
                'txstatus' => 1,
                'receiver' => '0557560032',
                'transactionid' => '47863760',
                'externalref' => 'NIDLO-test-1',
                'thirdpartyref' => '351779816817',
                'receivername' => 'SOLOMON NII AMU DARKU',
                'amount' => '5.00',
                'amountfee' => '5',
                'networkfee' => '0.00',
                'fee' => '0.00',
            ],
            'go' => null,
        ], 200),
    ]);

    $moolre = new MoolreService(
        baseUrl: 'https://api.moolre.com',
        apiUser: 'u',
        publicKey: 'p',
        secretKey: 's',
        accountNumber: 'acct',
    );

    $result = $moolre->initiateTransfer(
        reference: 'NIDLO-test-1',
        amountInPesewas: 500,
        phone: '0557560032',
        network: 'mtn',
        name: 'TEST',
    );

    expect($result->success)->toBeTrue();
    expect($result->providerReference)->toBe('47863760');
    // Array message flattened to a single string for storage / display.
    expect($result->message)->toContain('Pay out Successful');
});

it('converts +233 phone to local 0XXX before sending to Moolre', function (): void {
    Http::fake([
        'api.moolre.com/open/transact/transfer' => Http::response([
            'status' => 1,
            'code' => 'OBGH01',
            'data' => 'tx-1',
        ], 200),
    ]);

    $moolre = new MoolreService(
        baseUrl: 'https://api.moolre.com',
        apiUser: 'u',
        publicKey: 'p',
        secretKey: 's',
        accountNumber: 'acct',
    );

    $moolre->initiateTransfer(
        reference: 'r',
        amountInPesewas: 500,
        phone: '+233244000001',
        network: 'mtn',
        name: 'TEST',
    );

    Http::assertSent(fn ($request) => $request->data()['receiver'] === '0244000001');
});

it('maps networks to the correct Moolre transfer channel codes', function (): void {
    Http::fake([
        'api.moolre.com/open/transact/transfer' => Http::response([
            'status' => 1,
            'code' => 'OBGH01',
            'data' => 'tx',
        ], 200),
    ]);

    $moolre = new MoolreService(
        baseUrl: 'https://api.moolre.com',
        apiUser: 'u',
        publicKey: 'p',
        secretKey: 's',
        accountNumber: 'acct',
    );

    $cases = [
        ['mtn', '1'],
        ['momo_mtn', '1'],
        ['vodafone', '6'],
        ['telecel', '6'],
        ['airteltigo', '5'],
        ['at', '5'],
    ];

    foreach ($cases as [$network, $expectedChannel]) {
        $moolre->initiateTransfer(
            reference: "r-{$network}",
            amountInPesewas: 100,
            phone: '0244000001',
            network: $network,
            name: 'TEST',
        );
    }

    foreach ($cases as [$network, $expectedChannel]) {
        Http::assertSent(fn ($request) => $request->data()['externalref'] === "r-{$network}"
            && $request->data()['channel'] === $expectedChannel);
    }
});
