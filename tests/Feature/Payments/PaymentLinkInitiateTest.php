<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentLinkStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentLink;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PaystackService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * BE-NIDLO-PAY-LINK-INIT-01 - anonymous pay-by-link mutation + the
 * webhook hook that flips the link to `used` when the gateway confirms.
 */
function pliOrder(?User $designer = null): Order
{
    $designer ??= User::factory()->designer()->create();
    WalletAccount::factory()->primary()->create(['user_id' => $designer->id]);
    $client = User::factory()->client()->create();

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50_000,
    ]);
}

function pliLink(Order $order, array $attrs = []): PaymentLink
{
    return PaymentLink::factory()->create(array_merge([
        'order_id' => $order->id,
        'amount_pesewas' => 25_000,
        'label' => 'Deposit',
        'status' => PaymentLinkStatus::Active,
    ], $attrs));
}

beforeEach(function () {
    $this->moolreMock = Mockery::mock(MoolreService::class);
    $this->moolreMock->shouldReceive('provider')->andReturn(PaymentProvider::Moolre)->byDefault();
    $this->moolreMock->shouldReceive('supportsMethod')->andReturn(true)->byDefault();
    $this->moolreMock->shouldReceive('initializePayment')
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Payment prompt sent.',
            provider: PaymentProvider::Moolre,
            providerReference: 'moolre-tx-anon-1',
            providerStatus: 'pending',
            data: [],
        ))
        ->byDefault();
    $this->app->instance(MoolreService::class, $this->moolreMock);

    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->paystackMock->shouldReceive('provider')->andReturn(PaymentProvider::Paystack)->byDefault();
    $this->paystackMock->shouldReceive('supportsMethod')->andReturn(true)->byDefault();
    $this->app->instance(PaystackService::class, $this->paystackMock);
});

function pliMutation(array $input): \Illuminate\Testing\TestResponse
{
    return test()->postJson('/graphql', [
        'query' => '
            mutation Init($input: InitiatePaymentByLinkInput!) {
                initiatePaymentByLink(input: $input) {
                    payment { id orderId amount status }
                    requiresOtp
                    sessionId
                    isMomo
                }
            }
        ',
        'variables' => ['input' => $input],
    ]);
}

it('initiates an anonymous payment using a valid active token', function () {
    $order = pliOrder();
    $link = pliLink($order, ['amount_pesewas' => 30_000]);

    $response = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
        'callbackUrl' => 'https://nidlo.test/pay/'.$link->token,
        'phone' => '0241111111',
    ]);

    $response->assertSuccessful();
    $response->assertJsonMissingPath('errors');

    $payment = Payment::firstWhere('payment_link_id', $link->id);
    expect($payment)->not->toBeNull()
        ->and($payment->payer_id)->toBeNull()
        ->and((int) $payment->amount)->toBe(30_000)
        ->and($payment->status)->toBe(PaymentStatus::Pending);
});

it('rejects revoked tokens before touching the gateway', function () {
    $order = pliOrder();
    $link = pliLink($order, ['status' => PaymentLinkStatus::Revoked]);

    $this->moolreMock->shouldNotReceive('initializePayment');

    $response = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
        'callbackUrl' => 'https://nidlo.test/pay/'.$link->token,
        'phone' => '0241111111',
    ]);

    expect($response->json('errors.0.extensions.validation')['token'][0])
        ->toContain('revoked');
    expect(Payment::where('payment_link_id', $link->id)->count())->toBe(0);
});

it('rejects already-paid tokens', function () {
    $order = pliOrder();
    $link = pliLink($order, ['status' => PaymentLinkStatus::Used]);

    $response = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
        'callbackUrl' => 'https://nidlo.test/pay/'.$link->token,
        'phone' => '0241111111',
    ]);

    expect($response->json('errors.0.extensions.validation')['token'][0])
        ->toContain('already been paid');
});

it('rejects unknown tokens', function () {
    pliOrder();
    $response = pliMutation([
        'token' => 'not-a-real-token',
        'method' => 'momo_mtn',
        'callbackUrl' => 'https://nidlo.test/pay/x',
        'phone' => '0241111111',
    ]);

    expect($response->json('errors.0.extensions.validation')['token'][0])
        ->toContain('no longer valid');
});

it('dedupes a retry using the same idempotencyKey + token', function () {
    $order = pliOrder();
    $link = pliLink($order);
    $idempotencyKey = '7e6f31cf-4d9a-4d6b-9c2d-5e3f4a5b6c7d';

    $first = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
        'callbackUrl' => 'https://nidlo.test/pay/'.$link->token,
        'phone' => '0241111111',
        'idempotencyKey' => $idempotencyKey,
    ]);
    $first->assertSuccessful();

    $second = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
        'callbackUrl' => 'https://nidlo.test/pay/'.$link->token,
        'phone' => '0241111111',
        'idempotencyKey' => $idempotencyKey,
    ]);
    $second->assertSuccessful();

    expect(Payment::where('payment_link_id', $link->id)->count())->toBe(1);
});

it('throttles initiate calls past the per-token cap (10/hour)', function () {
    \Illuminate\Support\Facades\RateLimiter::clear('plink-init-ip:127.0.0.1');

    $order = pliOrder();
    $link = pliLink($order);

    for ($i = 0; $i < 10; $i++) {
        $r = pliMutation([
            'token' => $link->token,
            'method' => 'momo_mtn',
            'callbackUrl' => 'https://nidlo.test/pay/'.$link->token,
            'phone' => '0241111111',
            'idempotencyKey' => "key-$i",
        ]);
        $r->assertSuccessful();
    }

    $blocked = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
        'callbackUrl' => 'https://nidlo.test/pay/'.$link->token,
        'phone' => '0241111111',
        'idempotencyKey' => 'key-11th',
    ]);

    expect($blocked->json('errors.0.message'))->toContain('Rate limit');
});

it('flips the link to Used when the webhook confirms the payment succeeded', function () {
    $order = pliOrder();
    $link = pliLink($order);

    $service = app(PaymentService::class);
    $payment = $service->initiateByLink(
        link: $link,
        method: \App\Enums\PaymentMethod::MomoMtn,
        callbackUrl: 'https://nidlo.test/cb',
        phone: '0241111111',
    );
    expect($link->fresh()->status)->toBe(PaymentLinkStatus::Active);

    $service->handlePaymentSuccess($payment->reference, [
        'txstatus' => 1,
        'transactionid' => 'tx-success-1',
    ]);

    $link->refresh();
    expect($link->status)->toBe(PaymentLinkStatus::Used)
        ->and($link->payment_id)->toBe($payment->id)
        ->and($link->used_at)->not->toBeNull();
});
