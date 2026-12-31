<?php

declare(strict_types=1);

use App\Enums\MomoNetwork;
use App\Enums\PaymentProvider;
use App\Enums\WalletType;
use App\Models\User;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaystackService;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * BE-C3 - the wallet phone-name verification chain.
 *
 * Moolre is primary (it's the gateway that actually disburses payouts,
 * so its name catalogue is what matters at transfer time), Paystack is
 * the fallback. Whatever name comes back from the gateway becomes the
 * stored account_name; the client-supplied name is never trusted -
 * relying on it would let a designer point payouts at any phone with
 * a fabricated holder name and drain the platform on next payout.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->moolreMock = Mockery::mock(MoolreService::class);
    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->app->instance(MoolreService::class, $this->moolreMock);
    $this->app->instance(PaystackService::class, $this->paystackMock);
    $this->walletService = app(WalletService::class);
});

it('uses Moolre when it succeeds and never touches Paystack', function () {
    $this->moolreMock->shouldReceive('validateAccount')
        ->once()
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'OK',
            provider: PaymentProvider::Moolre,
            data: [
                'account_name' => 'Solomon Nii Amu Darku',
                'account_number' => '0557560032',
            ],
        ));
    $this->paystackMock->shouldNotReceive('resolveAccount');

    $result = $this->walletService->resolveMomoAccount('0557560032', MomoNetwork::Mtn);

    expect($result['account_name'])->toBe('Solomon Nii Amu Darku')
        ->and($result['account_number'])->toBe('0557560032')
        ->and($result['source'])->toBe('moolre');
});

it('falls back to Paystack when Moolre validation fails', function () {
    $this->moolreMock->shouldReceive('validateAccount')
        ->once()
        ->andReturn(GatewayResponse::failed(
            PaymentProvider::Moolre,
            'Moolre temporarily unavailable',
        ));
    $this->paystackMock->shouldReceive('resolveAccount')
        ->once()
        ->with('0557560032', 'MTN')
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Account resolved.',
            provider: PaymentProvider::Paystack,
            data: [
                'account_name' => 'Solomon Nii Amu Darku',
                'account_number' => '0557560032',
            ],
        ));

    $result = $this->walletService->resolveMomoAccount('0557560032', MomoNetwork::Mtn);

    expect($result['account_name'])->toBe('Solomon Nii Amu Darku')
        ->and($result['source'])->toBe('paystack');
});

it('throws a friendly ValidationException when both gateways fail', function () {
    $this->moolreMock->shouldReceive('validateAccount')
        ->once()
        ->andReturn(GatewayResponse::failed(PaymentProvider::Moolre, 'Moolre down'));
    $this->paystackMock->shouldReceive('resolveAccount')
        ->once()
        ->andReturn(GatewayResponse::failed(PaymentProvider::Paystack, 'Account not found'));

    $thrown = null;
    try {
        $this->walletService->resolveMomoAccount('0557560032', MomoNetwork::Mtn);
    } catch (ValidationException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull();
    $errors = $thrown->errors();
    expect($errors)->toHaveKey('phone');
    $message = $errors['phone'][0] ?? '';
    expect($message)->toContain('verify this phone number')
        ->and($message)->not->toContain('Moolre')
        ->and($message)->not->toContain('Paystack');
});

it('stores the Moolre-verified name on addAndVerifyWallet, ignoring the client value', function () {
    $user = User::factory()->create();

    $this->moolreMock->shouldReceive('validateAccount')
        ->once()
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'OK',
            provider: PaymentProvider::Moolre,
            data: [
                'account_name' => 'Solomon Nii Amu Darku',
                'account_number' => '0557560032',
            ],
        ));

    $wallet = $this->walletService->addAndVerifyWallet(
        holder: $user,
        type: WalletType::Momo,
        accountNumber: '0557560032',
        accountName: 'TOTALLY FAKE NAME',
        network: MomoNetwork::Mtn,
    );

    expect($wallet->account_name)->toBe('Solomon Nii Amu Darku')
        ->and($wallet->account_name)->not->toBe('TOTALLY FAKE NAME')
        ->and($wallet->is_verified)->toBeTrue();
});

it('MoolreService::validateAccount parses the real string-at-data response shape', function () {
    // Pins the actual Moolre /validate response shape:
    //   {"status":1,"code":"AVD01","message":"Successful","data":"BRIGHT BUAME"}
    // The verified name is at `data` as a plain STRING, not a nested
    // object. Earlier parser assumed data.name / data.recipientname
    // and silently returned empty, falling through to Paystack.
    $this->app->forgetInstance(MoolreService::class);

    Http::fake([
        '*/open/transact/validate' => Http::response([
            'status' => 1,
            'code' => 'AVD01',
            'message' => 'Successful',
            'data' => 'BRIGHT BUAME',
        ]),
    ]);

    $moolre = app(MoolreService::class);
    $response = $moolre->validateAccount('0557560032', 'mtn');

    expect($response->success)->toBeTrue()
        ->and($response->data['account_name'])->toBe('BRIGHT BUAME')
        ->and($response->data['account_number'])->toBe('0557560032')
        ->and($response->data['channel'])->toBe('1');
});

it('MoolreService::validateAccount maps networks to validation channel codes', function () {
    // Drop the beforeEach Moolre mock so app(MoolreService::class) resolves
    // the REAL service for these HTTP-faked tests. This test uses the
    // defensive nested-object branch of the parser (the string-shape
    // branch is covered by the test above).
    $this->app->forgetInstance(MoolreService::class);

    Http::fake(function ($request) {
        $body = json_decode($request->body(), true);

        return Http::response([
            'status' => 1,
            'message' => 'OK',
            'data' => [
                'name' => 'Solomon Nii Amu Darku',
                'channel_echo' => $body['channel'] ?? null,
            ],
        ]);
    });

    $moolre = app(MoolreService::class);

    foreach ([
        MomoNetwork::Mtn->value => '1',
        MomoNetwork::Telecel->value => '6',
        MomoNetwork::At->value => '7',
    ] as $network => $expectedChannel) {
        $response = $moolre->validateAccount('0557560032', $network);
        expect($response->success)->toBeTrue()
            ->and($response->data['channel'])->toBe($expectedChannel)
            ->and($response->data['account_name'])->toBe('Solomon Nii Amu Darku');
    }
});

it('MoolreService::validateAccount hits the real Moolre endpoint and parses the response', function () {
    // Live integration test. Skips automatically when the testing env
    // doesn't have a real Moolre sandbox key set, so CI / fresh checkouts
    // stay green. Run locally with real creds in .env.testing:
    //   MOOLRE_API_USER=snad
    //   MOOLRE_SECRET_KEY=<real-sandbox-key>
    //   MOOLRE_ACCOUNT_NUMBER=10800606069738
    //   MOOLRE_BASE_URL=https://api.moolre.com
    // Heuristic: real Moolre JWT keys are ~150+ chars. Anything under
    // 32 chars is a placeholder (`test_*`, `xxx`, empty, etc.) and we
    // skip rather than firing a junk auth attempt at Moolre.
    // /validate authenticates via public_key (X-API-PUBKEY), so that's
    // the credential we need set for this test to fire.
    $publicKey = (string) config('moolre.public_key', '');
    $accountNumber = (string) config('moolre.account_number', '');
    $isPlaceholder = fn (string $v): bool => $v === ''
        || strlen($v) < 32
        || str_starts_with($v, 'test_');

    if ($isPlaceholder($publicKey) || strlen($accountNumber) < 8) {
        $this->markTestSkipped('Real Moolre creds not configured in .env.testing - skipping live integration check. Set MOOLRE_PUBLIC_KEY + MOOLRE_ACCOUNT_NUMBER in .env.testing to run this.');
    }

    $this->app->forgetInstance(MoolreService::class);
    $moolre = app(MoolreService::class);
    $response = $moolre->validateAccount('0557560032', 'mtn');

    expect($response->success)->toBeTrue()
        ->and($response->message)->not->toBeEmpty()
        ->and($response->data['account_name'])->not->toBeEmpty()
        ->and($response->data['account_number'])->toBe('0557560032')
        ->and($response->data['channel'])->toBe('1');
});

it('MoolreService::validateAccount returns failure shape when Moolre status != 1', function () {
    $this->app->forgetInstance(MoolreService::class);

    Http::fake([
        '*/open/transact/validate' => Http::response([
            'status' => 0,
            'code' => 'V404',
            'message' => 'Phone not found on network.',
        ]),
    ]);

    $moolre = app(MoolreService::class);
    $response = $moolre->validateAccount('0557560032', 'mtn');

    expect($response->success)->toBeFalse()
        ->and($response->message)->toContain('Phone not found');
});
