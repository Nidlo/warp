<?php

declare(strict_types=1);

use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Services\Payment\FeeService;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PayoutService;
use App\Services\Payment\PaystackService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Enable auto-payout for tests
    config(['fees.auto_payout' => true]);

    // Mock gateway services
    $this->moolreMock = Mockery::mock(MoolreService::class);
    $this->moolreMock->shouldReceive('provider')->andReturn(PaymentProvider::Moolre);
    $this->moolreMock->shouldReceive('supportsMethod')->andReturn(true);

    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->paystackMock->shouldReceive('provider')->andReturn(PaymentProvider::Paystack);

    $this->app->instance(MoolreService::class, $this->moolreMock);
    $this->app->instance(PaystackService::class, $this->paystackMock);

    $this->gatewayManager = new PaymentGatewayManager(
        moolre: $this->moolreMock,
        paystack: $this->paystackMock,
    );
    $this->app->instance(PaymentGatewayManager::class, $this->gatewayManager);

    $this->feeService = new FeeService();
    $this->payoutService = new PayoutService($this->gatewayManager, $this->feeService);
});

it('processes instant payout to designer after successful payment', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    $client = User::factory()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'confirmed_price' => 50000,
    ]);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000, // deposit
        'status' => PaymentStatus::Success,
        'provider' => PaymentProvider::Moolre,
    ]);

    $this->moolreMock->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Transfer initiated.',
            provider: PaymentProvider::Moolre,
            providerReference: 'TXN123',
            providerStatus: 'pending',
        ));

    $payout = $this->payoutService->processInstantPayout($payment);

    expect($payout)->not->toBeNull()
        ->and($payout->status)->toBe(PayoutStatus::Processing)
        ->and($payout->gross_amount)->toBe(25000)
        ->and($payout->fee_rate)->toBe(10)
        ->and($payout->platform_fee)->toBe(2500) // 10%
        ->and($payout->net_amount)->toBe(22500)
        ->and($payout->designer_id)->toBe($designer->id)
        ->and($payout->recipient_phone)->toBe('+233241234567')
        ->and($payout->recipient_network)->toBe('mtn')
        ->and($payout->provider_reference)->toBe('TXN123');
});

it('prevents duplicate payout for same payment', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    $client = User::factory()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'confirmed_price' => 50000,
    ]);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Success,
    ]);

    // Create existing payout
    $existing = Payout::factory()->create([
        'payment_id' => $payment->id,
        'designer_id' => $designer->id,
        'order_id' => $order->id,
    ]);

    $result = $this->payoutService->processInstantPayout($payment);

    expect($result->id)->toBe($existing->id);
    expect(Payout::where('payment_id', $payment->id)->count())->toBe(1);
});

it('handles failed transfer gracefully', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    $client = User::factory()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'confirmed_price' => 50000,
    ]);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Success,
        'provider' => PaymentProvider::Moolre,
    ]);

    // Both gateways fail
    $this->moolreMock->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(GatewayResponse::failed(PaymentProvider::Moolre, 'Insufficient balance'));

    $this->paystackMock->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(GatewayResponse::failed(PaymentProvider::Paystack, 'Transfer failed'));

    $payout = $this->payoutService->processInstantPayout($payment);

    expect($payout)->not->toBeNull()
        ->and($payout->status)->toBe(PayoutStatus::Failed);
});

it('marks payout as successful', function () {
    $payout = Payout::factory()->processing()->create();

    $result = $this->payoutService->markPayoutSuccess($payout->reference, ['txid' => 'ABC']);

    expect($result->status)->toBe(PayoutStatus::Success)
        ->and($result->transferred_at)->not->toBeNull();
});

it('marks payout as failed', function () {
    $payout = Payout::factory()->processing()->create();

    $result = $this->payoutService->markPayoutFailed($payout->reference, ['error' => 'declined']);

    expect($result->status)->toBe(PayoutStatus::Failed);
});

it('detects MTN network from phone number', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    $client = User::factory()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'confirmed_price' => 50000,
    ]);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Success,
        'provider' => PaymentProvider::Moolre,
    ]);

    $this->moolreMock->shouldReceive('initiateTransfer')
        ->once()
        ->withArgs(function (string $ref, int $amount, string $phone, string $network) {
            return $network === 'mtn';
        })
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Transfer initiated.',
            provider: PaymentProvider::Moolre,
            providerStatus: 'pending',
        ));

    $this->payoutService->processInstantPayout($payment);
});

it('detects Telecel network from phone number', function () {
    $designer = User::factory()->create(['phone' => '+233201234567']);
    $client = User::factory()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'confirmed_price' => 50000,
    ]);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Success,
        'provider' => PaymentProvider::Moolre,
    ]);

    $this->moolreMock->shouldReceive('initiateTransfer')
        ->once()
        ->withArgs(function (string $ref, int $amount, string $phone, string $network) {
            return $network === 'vodafone';
        })
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Transfer initiated.',
            provider: PaymentProvider::Moolre,
            providerStatus: 'pending',
        ));

    $this->payoutService->processInstantPayout($payment);
});

it('skips payout when designer has no phone', function () {
    $designer = User::factory()->create(['phone' => null]);
    $client = User::factory()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'confirmed_price' => 50000,
    ]);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Success,
    ]);

    $result = $this->payoutService->processInstantPayout($payment);

    expect($result)->toBeNull();
    expect(Payout::count())->toBe(0);
});
