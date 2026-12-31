<?php

declare(strict_types=1);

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

    $this->feeService = new FeeService;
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

    // Primary gateway is Moolre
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

it('throws on failed transfer + reverses ledger so the queue can retry', function () {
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

    // Same-gateway rule: payout uses the payment's provider only,
    // no fallback to a different gateway. Paystack must NOT be hit.
    $this->moolreMock->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(GatewayResponse::failed(PaymentProvider::Moolre, 'Transfer failed'));
    $this->paystackMock->shouldNotReceive('initiateTransfer');

    expect(fn () => $this->payoutService->processInstantPayout($payment))
        ->toThrow(\RuntimeException::class, 'Gateway transfer failed');

    // Row exists in Failed state for ops visibility.
    $payout = Payout::firstWhere('payment_id', $payment->id);
    expect($payout->status)->toBe(PayoutStatus::Failed);

    // Ledger: external-withdrawal was reversed, net amount sits back
    // in the designer's virtual wallet so the in-app balance is right.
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

    // Primary gateway is Moolre
    $this->moolreMock->shouldReceive('initiateTransfer')
        ->once()
        ->withArgs(function (string $ref, int $amount, string $phone, string $network, string $name) {
            return $network === 'telecel' && $phone === '+233201234567' && $name === 'Kofi Mensah';
        })
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Transfer initiated.',
            provider: PaymentProvider::Moolre,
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

// ── retryPayout edge cases (BE-NIDLO-PAYOUT-11) ──────────────────────────

it('retryPayout is a no-op when payout is not failed', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    $payout = Payout::factory()->create([
        'designer_id' => $designer->id,
        'status' => PayoutStatus::Success,
    ]);

    $before = $payout->reference;
    $result = $this->payoutService->retryPayout($payout);

    expect($result->reference)->toBe($before);
    expect($result->status)->toBe(PayoutStatus::Success);
});

it('retryPayout records retry_error when designer wallet has insufficient balance', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    $designer->deposit(0); // empty wallet
    WalletAccount::factory()->primary()->mtn()->create([
        'user_id' => $designer->id,
        'account_number' => '+233241234567',
        'account_name' => 'Kofi Mensah',
    ]);

    $payout = Payout::factory()->create([
        'designer_id' => $designer->id,
        'net_amount' => 22_500,
        'status' => PayoutStatus::Failed,
        'recipient_phone' => '+233241234567',
        'recipient_network' => 'mtn',
        'recipient_name' => 'Kofi Mensah',
    ]);

    $result = $this->payoutService->retryPayout($payout);

    // Status stays Failed (no successful retry); metadata records why.
    expect($result->status)->toBe(PayoutStatus::Failed);
    expect($result->metadata['retry_error'] ?? null)->toContain('Insufficient wallet balance');
});

it('retryPayout returns the payout unchanged when no recipient phone is available', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    // No primary wallet account, no recipient_phone on the payout row.
    $payout = Payout::factory()->create([
        'designer_id' => $designer->id,
        'status' => PayoutStatus::Failed,
        'recipient_phone' => null,
    ]);

    $before = $payout->reference;
    $result = $this->payoutService->retryPayout($payout);

    expect($result->reference)->toBe($before);
    expect($result->status)->toBe(PayoutStatus::Failed);
});

// ── processInstantPayout net<=0 branch (BE-NIDLO-PAYOUT-12) ──────────────

it('skips payout creation when calculated net is zero or negative', function () {
    config()->set('fees.auto_payout_enabled', true);

    $designer = User::factory()->create(['phone' => '+233241234567']);
    $client = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => 'confirmed',
        'confirmed_price' => 100,
    ]);

    // Amount = minimum_fee = 100 pesewas. Fee gets capped to gross →
    // net = 0 → service returns null without writing a Payout row.
    $payment = Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 100,
    ]);

    $result = $this->payoutService->processInstantPayout($payment);

    expect($result)->toBeNull();
    expect(Payout::where('payment_id', $payment->id)->count())->toBe(0);
});

// ── markPayoutFailed edge cases (BE-NIDLO-PAYOUT-10 / BE-M15) ──────────

it('markPayoutFailed is idempotent - calling on an already-failed payout is a no-op', function () {
    $designer = User::factory()->create(['phone' => '+233241234567']);
    $designer->deposit(50_000); // fund so a single reversal doesn't bring us to 0

    $payout = Payout::factory()->create([
        'designer_id' => $designer->id,
        'net_amount' => 22_500,
        'status' => PayoutStatus::Failed,
    ]);

    $balanceBefore = $designer->balanceInt;
    $result = $this->payoutService->markPayoutFailed($payout->reference, ['error' => 'replay']);

    expect($result->status)->toBe(PayoutStatus::Failed);
    // Crucially: the reversal does NOT fire a second time, so the wallet
    // balance is unchanged (otherwise we'd double-credit the designer).
    expect($designer->fresh()->balanceInt)->toBe($balanceBefore);
});

it('markPayoutFailed returns null + logs when reference does not exist', function () {
    \Illuminate\Support\Facades\Log::spy();

    $result = $this->payoutService->markPayoutFailed('PAYOUT-doesnt-exist-99999');

    expect($result)->toBeNull();
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
        ->with('Payout not found for reference', \Mockery::on(fn ($ctx) => ($ctx['reference'] ?? null) === 'PAYOUT-doesnt-exist-99999'
        ));
});

// ── forceWithdraw audit alert (BE-NIDLO-PAYOUT-10 / BE-M15) ────────────

it('logs a Sentry-routable warning when forceWithdraw absorbs platform loss', function () {
    \Illuminate\Support\Facades\Log::spy();

    $designer = User::factory()->create(['phone' => '+233241234567']);
    // Deposit less than the payout amount so forceWithdraw triggers.
    $designer->deposit(5_000);
    $client = User::factory()->create();

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => 'confirmed',
        'confirmed_price' => 50_000,
    ]);
    $payment = Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25_000,
    ]);
    $payout = Payout::factory()->create([
        'payment_id' => $payment->id,
        'designer_id' => $designer->id,
        'order_id' => $order->id,
        'net_amount' => 22_500,
        // Command only processes WalletPending - that's the "designer
        // never added a wallet" status flow that triggers forceWithdraw.
        'status' => PayoutStatus::WalletPending,
        'created_at' => now()->subDays(2),
    ]);

    // PaymentService dependency for the command - keep the refund call
    // a no-op so the test focuses purely on the forceWithdraw branch.
    $paymentService = \Mockery::mock(\App\Services\Payment\PaymentService::class);
    $paymentService->shouldReceive('initiateRefund')->andReturnUsing(function ($p) {
        $p->status = PaymentStatus::Refunded;

        return $p;
    });
    $this->app->instance(\App\Services\Payment\PaymentService::class, $paymentService);

    \Illuminate\Support\Facades\Artisan::call('payouts:refund-unclaimed', ['--hours' => 0]);

    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
        ->with('Platform-absorbed loss on forceWithdraw', \Mockery::on(fn ($ctx) => ($ctx['designer_id'] ?? null) === $designer->id
            && ($ctx['payout_id'] ?? null) === $payout->id
            && ($ctx['platform_loss'] ?? null) === 22_500 - 5_000
        ));
});

it('sends a wallet_pending payout through the gateway that took the payment once the designer has an account', function () {
    $designer = User::factory()->create();
    $client = User::factory()->create();
    $order = Order::factory()->create(['designer_id' => $designer->id, 'client_id' => $client->id, 'confirmed_price' => 50000]);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Success,
        'provider' => PaymentProvider::Moolre,
    ]);

    $payout = $this->payoutService->processInstantPayout($payment);
    expect($payout->provider)->toBe(PaymentProvider::Moolre);

    WalletAccount::factory()->primary()->mtn()->create(['user_id' => $designer->id, 'account_number' => '+233245555555']);
    $this->moolreMock->shouldReceive('initiateTransfer')->once()->andReturn(new GatewayResponse(
        success: true,
        message: 'Transfer initiated.',
        provider: PaymentProvider::Moolre,
        providerReference: 'TXN-PENDING',
        providerStatus: 'pending',
    ));

    $this->payoutService->processWalletPendingPayouts($designer->id);

    expect($payout->refresh()->status)->toBe(PayoutStatus::Processing)
        ->and($payout->recipient_phone)->toBe('+233245555555')
        ->and($designer->refresh()->balanceInt)->toBe(0);
});
