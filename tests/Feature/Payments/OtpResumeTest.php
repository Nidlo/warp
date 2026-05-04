<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaystackService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function otpOrder(): Order
{
    $client = User::factory()->client()->create(['phone' => '+233241234567']);
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
        'budget_min' => 30000,
        'budget_max' => 50000,
    ]);
}

beforeEach(function (): void {
    // Mock Moolre (primary) — default successful path
    $this->moolreMock = Mockery::mock(MoolreService::class);
    $this->moolreMock->shouldReceive('provider')->andReturn(PaymentProvider::Moolre)->byDefault();
    $this->moolreMock->shouldReceive('supportsMethod')->andReturn(true)->byDefault();

    // Mock Paystack (fallback)
    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->paystackMock->shouldReceive('provider')->andReturn(PaymentProvider::Paystack)->byDefault();
    $this->paystackMock->shouldReceive('supportsMethod')->andReturn(false)->byDefault();

    $manager = new PaymentGatewayManager($this->moolreMock, $this->paystackMock);
    $this->app->instance(PaymentGatewayManager::class, $manager);
    $this->app->instance(MoolreService::class, $this->moolreMock);
});

it('resumes an OTP payment and clears the session_id on success', function (): void {
    $order = otpOrder();
    /** @var User $client */
    $client = User::find($order->client_id);

    // Existing pending payment awaiting OTP (created by first initiation call)
    $pending = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Pending,
        'session_id' => 'session-abc-123',
        'metadata' => ['requires_otp' => true],
    ]);

    // Moolre returns success after OTP submission
    $this->moolreMock->shouldReceive('initializePayment')
        ->once()
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Payment successful.',
            provider: PaymentProvider::Moolre,
            providerReference: 'moolre-otp-ok',
            providerStatus: 'success',
            data: [],
        ));

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) {
                    payment { id status }
                    requiresOtp
                    sessionId
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/callback',
                'phone' => '0241234567',
                'otp' => '123456',
                'sessionId' => 'session-abc-123',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.initiatePayment');

    expect($data['requiresOtp'])->toBeFalse();
    expect($data['sessionId'])->toBeNull();

    // Session should be cleared on the payment record
    $pending->refresh();
    expect($pending->session_id)->toBeNull();
    expect($pending->provider_reference)->toBe('moolre-otp-ok');
});

it('returns an error when the OTP session is not found', function (): void {
    $order = otpOrder();
    /** @var User $client */
    $client = User::find($order->client_id);

    // No pending payment with this session_id exists
    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) {
                    payment { id }
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/callback',
                'otp' => '999999',
                'sessionId' => 'nonexistent-session',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeEmpty();
});

it('returns an error when Moolre rejects the OTP', function (): void {
    $order = otpOrder();
    /** @var User $client */
    $client = User::find($order->client_id);

    Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Pending,
        'session_id' => 'session-bad-otp',
        'metadata' => ['requires_otp' => true],
    ]);

    $this->moolreMock->shouldReceive('initializePayment')
        ->once()
        ->andReturn(GatewayResponse::failed(PaymentProvider::Moolre, 'Invalid OTP.'));

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) {
                    payment { id }
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/callback',
                'otp' => '000000',
                'sessionId' => 'session-bad-otp',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeEmpty();
});
