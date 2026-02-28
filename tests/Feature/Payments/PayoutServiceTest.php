<?php

declare(strict_types=1);

use App\Enums\MomoNetwork;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\PlatformAccount;
use App\Models\User;
use App\Models\WalletAccount;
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

it('processes instant payout with ledger flow when designer has wallet account', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    WalletAccount::factory()->primary()->mtn()->create(['user_id' => $designer->id]);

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

    // Primary gateway is Paystack
    $this->paystackMock->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Transfer initiated.',
            provider: PaymentProvider::Paystack,
            providerReference: 'TXN123',
            providerStatus: 'pending',
        ));

    $payout = $this->payoutService->processInstantPayout($payment);

    expect($payout)->not->toBeNull()
        ->and($payout->status)->toBe(PayoutStatus::Processing)
        ->and($payout->gross_amount)->toBe(25000)
        ->and($payout->fee_rate)->toBe(10)
        ->and($payout->platform_fee)->toBe(2500)
        ->and($payout->net_amount)->toBe(22500)
        ->and($payout->designer_id)->toBe($designer->id)
        ->and($payout->recipient_phone)->toBe('+233241234567')
        ->and($payout->recipient_network)->toBe('mtn')
        ->and($payout->provider_reference)->toBe('TXN123');

    // Verify ledger: platform wallet received deposit and transferred net
    $platform = PlatformAccount::resolve();
    expect($platform->balanceInt)->toBe(2500); // fee stays in platform

    // Designer's virtual wallet was withdrawn (money sent to MoMo)
    $designer->refresh();
    expect($designer->balanceInt)->toBe(0);
});

it('creates wallet_pending payout when designer has no wallet account', function () {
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

    $payout = $this->payoutService->processInstantPayout($payment);

    expect($payout)->not->toBeNull()
        ->and($payout->status)->toBe(PayoutStatus::WalletPending)
        ->and($payout->net_amount)->toBe(22500)
        ->and($payout->metadata)->toHaveKey('reason', 'no_payout_account');

    // Verify ledger: net amount stays in designer's virtual wallet
    $designer->refresh();
    expect($designer->balanceInt)->toBe(22500);

    // Platform retains the fee
    $platform = PlatformAccount::resolve();
    expect($platform->balanceInt)->toBe(2500);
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

it('handles failed transfer gracefully with ledger reversal', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    WalletAccount::factory()->primary()->mtn()->create(['user_id' => $designer->id]);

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

    // Primary gateway (Paystack) fails — no fallback since Paystack IS the primary
    $this->paystackMock->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(GatewayResponse::failed(PaymentProvider::Paystack, 'Transfer failed'));

    $payout = $this->payoutService->processInstantPayout($payment);

    expect($payout)->not->toBeNull()
        ->and($payout->status)->toBe(PayoutStatus::Failed);

    // Ledger: withdrawal was reversed, net amount deposited back to designer
    $designer->refresh();
    expect($designer->balanceInt)->toBe(22500);
});

it('marks payout as successful', function () {
    $payout = Payout::factory()->processing()->create();

    $result = $this->payoutService->markPayoutSuccess($payout->reference, ['txid' => 'ABC']);

    expect($result->status)->toBe(PayoutStatus::Success)
        ->and($result->transferred_at)->not->toBeNull();
});

it('marks payout as failed and reverses wallet withdrawal', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    $designer->deposit(0); // Initialize wallet
    $payout = Payout::factory()->processing()->create([
        'designer_id' => $designer->id,
        'net_amount' => 22500,
    ]);

    $result = $this->payoutService->markPayoutFailed($payout->reference, ['error' => 'declined']);

    expect($result->status)->toBe(PayoutStatus::Failed);

    // Verify reversal deposit
    $designer->refresh();
    expect($designer->balanceInt)->toBe(22500);
});

it('uses wallet account details for network detection', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    WalletAccount::factory()->primary()->telecel()->create([
        'user_id' => $designer->id,
        'account_name' => 'Kofi Mensah',
    ]);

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

    // Primary gateway is Paystack
    $this->paystackMock->shouldReceive('initiateTransfer')
        ->once()
        ->withArgs(function (string $ref, int $amount, string $phone, string $network, string $name) {
            return $network === 'telecel' && $phone === '+233201234567' && $name === 'Kofi Mensah';
        })
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Transfer initiated.',
            provider: PaymentProvider::Paystack,
            providerStatus: 'pending',
        ));

    $payout = $this->payoutService->processInstantPayout($payment);

    expect($payout)->not->toBeNull()
        ->and($payout->recipient_network)->toBe('telecel')
        ->and($payout->recipient_phone)->toBe('+233201234567');
});

it('skips payout when auto_payout is disabled', function () {
    config(['fees.auto_payout' => false]);

    $payment = Payment::factory()->create([
        'amount' => 25000,
        'status' => PaymentStatus::Success,
    ]);

    $result = $this->payoutService->processInstantPayout($payment);

    expect($result)->toBeNull();
    expect(Payout::count())->toBe(0);
});
