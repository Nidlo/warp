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
            message: 'Payment link generated.',
            provider: PaymentProvider::Moolre,
            authorizationUrl: 'https://pos.moolre.com/test-hosted-page',
            providerReference: 'moolre-tx-anon-1',
            providerStatus: 'pending',
            data: [],
        ))
        ->byDefault();

    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->paystackMock->shouldReceive('provider')->andReturn(PaymentProvider::Paystack)->byDefault();
    $this->paystackMock->shouldReceive('supportsMethod')->andReturn(true)->byDefault();

    // Rebind the manager DIRECTLY with the mocks. PaymentServiceProvider
    // declares PaymentGatewayManager as a singleton, so just replacing
    // MoolreService::class in the container doesn't reach the cached
    // manager. Substituting the whole manager guarantees the resolver
    // sees the mocks.
    app()->instance(MoolreService::class, $this->moolreMock);
    app()->instance(PaystackService::class, $this->paystackMock);
    app()->instance(\App\Services\Payment\PaymentGatewayManager::class, new \App\Services\Payment\PaymentGatewayManager(
        moolre: $this->moolreMock,
        paystack: $this->paystackMock,
    ));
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

it('passes the surcharged total to the gateway and stores the breakdown on the Payment row', function () {
    \App\Models\PaymentSurchargeRate::updateOrCreate(
        ['country_code' => 'GH'],
        ['nidlo_margin_bps' => 200, 'nidlo_margin_cap_pesewas' => 2000, 'is_active' => true],
    );

    // Inspect what amount actually reached the gateway.
    $gatewayAmount = null;
    $this->moolreMock->shouldReceive('initializePayment')
        ->andReturnUsing(function ($data) use (&$gatewayAmount) {
            $gatewayAmount = $data->amountInPesewas;

            return new \App\Services\Payment\GatewayResponse(
                success: true,
                message: 'ok',
                provider: \App\Enums\PaymentProvider::Moolre,
                authorizationUrl: 'https://checkout.example/abc',
                providerReference: 'ref-1',
                providerStatus: 'pending',
                data: [],
            );
        });

    $order = pliOrder();
    $link = pliLink($order, ['amount_pesewas' => 10_000]);

    $response = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
    ]);
    $response->assertSuccessful();
    $response->assertJsonMissingPath('errors');

    expect($gatewayAmount)->toBe(10_200); // base 100 GHS + 2% margin

    $payment = Payment::firstWhere('payment_link_id', $link->id);
    expect((int) $payment->amount)->toBe(10_000)
        ->and((int) $payment->nidlo_margin_pesewas)->toBe(200)
        ->and((int) $payment->total_charged_pesewas)->toBe(10_200);
});

it('rejects revoked tokens before touching the gateway', function () {
    $order = pliOrder();
    $link = pliLink($order, ['status' => PaymentLinkStatus::Revoked]);

    $this->moolreMock->shouldNotReceive('initializePayment');

    $response = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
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
        'phone' => '0241111111',
        'idempotencyKey' => $idempotencyKey,
    ]);
    $first->assertSuccessful();

    $second = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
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
            'phone' => '0241111111',
            'idempotencyKey' => "key-$i",
        ]);
        $r->assertSuccessful();
    }

    $blocked = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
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
        callbackUrl: 'https://nidlo.test/api/webhooks/moolre',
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

// ── Slice 3b follow-up: pending-slot semantics ───────────────────────

it('does NOT collide with a stale in-app pending balance on the same order', function () {
    $order = pliOrder();
    $link = pliLink($order, ['amount_pesewas' => 30_000]);

    // An older in-app pending Balance Payment on the same order (the
    // exact scenario the user hit: an abandoned in-app attempt
    // blocking every future link payment until manually cleared).
    \App\Models\Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 50_000,
        'type' => \App\Enums\PaymentType::Balance,
        'status' => \App\Enums\PaymentStatus::Pending,
        'payment_link_id' => null,
        'reference' => 'STALE-INAPP-'.now()->timestamp,
    ]);

    $response = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
        'phone' => '0241111111',
    ]);

    $response->assertSuccessful();
    $response->assertJsonMissingPath('errors');
});

it('sweeps a stale link-driven pending before allowing a fresh attempt', function () {
    $order = pliOrder();
    $link = pliLink($order, ['amount_pesewas' => 30_000]);

    $stale = \App\Models\Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => null,
        'payment_link_id' => $link->id,
        'amount' => 30_000,
        'type' => \App\Enums\PaymentType::Balance,
        'status' => \App\Enums\PaymentStatus::Pending,
        'reference' => 'STALE-LINK-'.now()->timestamp,
        'created_at' => now()->subMinutes(10),
    ]);

    $response = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
        'phone' => '0241111111',
    ]);

    $response->assertSuccessful();
    $response->assertJsonMissingPath('errors');

    // Stale row swept by the > 6-min sweep before the resume check runs.
    $stale->refresh();
    expect($stale->status)->toBe(\App\Enums\PaymentStatus::Failed)
        ->and($stale->provider_status)->toBe('expired');
});

it('resumes the existing pending link payment on a second attempt (no double-charge)', function () {
    $order = pliOrder();
    $link = pliLink($order, ['amount_pesewas' => 30_000]);

    // First attempt creates a fresh-pending link Payment with an
    // authorization_url stored.
    $first = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
        'phone' => '0241111111',
        'idempotencyKey' => 'first-key',
    ]);
    $first->assertSuccessful();
    $firstPaymentId = $first->json('data.initiatePaymentByLink.payment.id');

    // Second attempt with a different idempotencyKey - sweep won't
    // catch the just-created row (too fresh) but the resume-or-
    // restart path returns the SAME row instead of erroring out.
    $second = pliMutation([
        'token' => $link->token,
        'method' => 'momo_mtn',
        'phone' => '0241111111',
        'idempotencyKey' => 'second-key',
    ]);

    $second->assertSuccessful();
    $second->assertJsonMissingPath('errors');
    expect($second->json('data.initiatePaymentByLink.payment.id'))
        ->toBe($firstPaymentId);

    expect(\App\Models\Payment::where('payment_link_id', $link->id)->count())->toBe(1);
});
