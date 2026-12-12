<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\PayoutStatus;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PayoutService;
use App\Services\Payment\PaystackService;
use App\Services\Payment\SurchargeService;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['moolre.webhook_secret' => 'test_moolre_secret']);
});

function settlementOrder(): Order
{
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50_000,
    ]);
}

function serviceWithMoolre(Closure $initialize): PaymentService
{
    $moolre = Mockery::mock(MoolreService::class);
    $moolre->shouldReceive('provider')->andReturn(PaymentProvider::Moolre);
    $moolre->shouldReceive('supportsMethod')->andReturn(true);
    $moolre->shouldReceive('initializePayment')->andReturnUsing($initialize);

    $paystack = Mockery::mock(PaystackService::class);
    $paystack->shouldReceive('provider')->andReturn(PaymentProvider::Paystack);
    $paystack->shouldReceive('initializePayment')->andReturn(GatewayResponse::failed(PaymentProvider::Paystack, 'Down.'));

    return new PaymentService(new PaymentGatewayManager($moolre, $paystack), app(SurchargeService::class));
}

function moolreCallback(string $externalRef, int $txStatus): array
{
    return [
        'status' => 1,
        'code' => 'P01',
        'message' => 'Transfer update',
        'data' => [
            'txstatus' => $txStatus,
            'externalref' => $externalRef,
            'transactionid' => 'MR-T-1',
            'secret' => 'test_moolre_secret',
        ],
    ];
}

it('stores the payment row before the gateway is called', function () {
    $order = settlementOrder();
    $rowExistedAtGatewayCall = null;

    $service = serviceWithMoolre(function ($data) use (&$rowExistedAtGatewayCall) {
        $rowExistedAtGatewayCall = Payment::query()->where('reference', $data->reference)->exists();

        return new GatewayResponse(
            success: true,
            message: 'OK',
            provider: PaymentProvider::Moolre,
            authorizationUrl: 'https://pay.example/x',
            providerStatus: 'pending',
        );
    });

    $payment = $service->initiatePayment(
        order: $order,
        payer: User::find($order->client_id),
        type: PaymentType::Deposit,
        method: PaymentMethod::MomoMtn,
        callbackUrl: 'https://example.com/callback',
    );

    expect($rowExistedAtGatewayCall)->toBeTrue()
        ->and($payment->provider)->toBe(PaymentProvider::Moolre)
        ->and($payment->metadata['authorization_url'])->toBe('https://pay.example/x');
});

it('keeps a failed row when every gateway rejects the payment', function () {
    $order = settlementOrder();
    $service = serviceWithMoolre(fn () => GatewayResponse::failed(PaymentProvider::Moolre, 'Rejected.'));

    expect(fn () => $service->initiatePayment(
        order: $order,
        payer: User::find($order->client_id),
        type: PaymentType::Deposit,
        method: PaymentMethod::MomoMtn,
        callbackUrl: 'https://example.com/callback',
    ))->toThrow(Illuminate\Validation\ValidationException::class);

    $payment = Payment::query()->where('order_id', $order->id)->sole();
    expect($payment->status)->toBe(PaymentStatus::Failed)
        ->and($payment->provider)->toBe(PaymentProvider::Paystack);
});

it('settles a Moolre payout from its transfer callback', function () {
    $payout = Payout::factory()->create(['status' => PayoutStatus::Processing]);

    $this->postJson('/api/webhooks/moolre', moolreCallback($payout->reference, 1))->assertOk();

    expect($payout->fresh()->status)->toBe(PayoutStatus::Success);
});

it('fails a Moolre payout from its transfer callback', function () {
    $payout = Payout::factory()->create(['status' => PayoutStatus::Processing]);

    $this->postJson('/api/webhooks/moolre', moolreCallback($payout->reference, 2))->assertOk();

    expect($payout->fresh()->status)->toBe(PayoutStatus::Failed);
});

it('settles a processing refund from its transfer callback', function () {
    $order = settlementOrder();
    $payment = Payment::factory()->deposit()->moolre()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'metadata' => ['refund_attempt' => ['status' => 'processing', 'reference' => 'REFUND-abc', 'amount' => 25_000]],
    ]);

    $this->postJson('/api/webhooks/moolre', moolreCallback('REFUND-abc', 1))->assertOk();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Refunded);
});

it('pays out pending payouts only after the wallet verification commits', function () {
    $designer = User::factory()->designer()->create();
    $wallet = WalletAccount::factory()->create(['user_id' => $designer->id, 'is_verified' => false]);
    $levelOutside = DB::transactionLevel();
    $levelAtPayout = null;

    $payouts = Mockery::mock(PayoutService::class);
    $payouts->shouldReceive('processWalletPendingPayouts')
        ->once()
        ->andReturnUsing(function () use (&$levelAtPayout) {
            $levelAtPayout = DB::transactionLevel();

            return [];
        });
    $this->app->instance(PayoutService::class, $payouts);

    app(WalletService::class)->verifyWallet($wallet);

    expect($levelAtPayout)->toBe($levelOutside);
});

it('reports transfers still unsettled after the threshold', function () {
    Log::spy();
    $stale = Payout::factory()->create(['status' => PayoutStatus::Processing]);
    Payout::query()->whereKey($stale->id)->update(['updated_at' => now()->subHours(3)]);
    Payout::factory()->create(['status' => PayoutStatus::Processing]);

    $this->artisan('payments:report-unsettled', ['--hours' => 2])
        ->expectsOutputToContain('Unsettled: 1 payout(s), 0 refund(s).')
        ->assertSuccessful();

    Log::shouldHaveReceived('warning')->with('Payout transfer still unsettled', Mockery::on(fn ($ctx) => $ctx['payout_id'] === $stale->id));
});
