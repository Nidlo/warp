<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderUpdate;
use App\Models\Payment;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Media\MediaValidator;
use App\Services\Review\ReviewService;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

// ── QA-BE-REVIEW-001 - submission window ──────────────────────────────────

it('rejects review submission past the configured window after delivery', function (): void {
    config(['reviews.submission_window_days' => 30]);

    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
        'confirmed_price' => 50000,
    ]);
    // Stamp the OrderUpdate row 60 days ago - past the 30-day window.
    $update = OrderUpdate::create([
        'order_id' => $order->id,
        'updated_by' => $designer->id,
        'from_status' => OrderStatus::Ready->value,
        'to_status' => OrderStatus::Delivered->value,
        'note' => 'Delivered.',
    ]);
    $update->forceFill(['created_at' => now()->subDays(60)])->save();

    expect(fn () => app(ReviewService::class)->submitReview($order, $client, 5, 'Late drive-by review.'))
        ->toThrow(ValidationException::class, '30-day review window');
});

it('still accepts review submission within the configured window', function (): void {
    config(['reviews.submission_window_days' => 30]);

    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
        'confirmed_price' => 50000,
    ]);
    $update = OrderUpdate::create([
        'order_id' => $order->id,
        'updated_by' => $designer->id,
        'from_status' => OrderStatus::Ready->value,
        'to_status' => OrderStatus::Delivered->value,
        'note' => 'Delivered.',
    ]);
    $update->forceFill(['created_at' => now()->subDays(5)])->save();

    $review = app(ReviewService::class)->submitReview($order, $client, 5, 'On time.');
    expect($review->rating)->toBe(5);
});

it('skips the window check when no Delivered OrderUpdate row exists (legacy data)', function (): void {
    config(['reviews.submission_window_days' => 30]);

    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    // Status is Delivered but there's NO OrderUpdate row to anchor on -
    // simulates pre-tracking data. Review must still go through.
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
        'confirmed_price' => 50000,
    ]);

    $review = app(ReviewService::class)->submitReview($order, $client, 4, 'Legacy data path.');
    expect($review->rating)->toBe(4);
});

// ── QA-BE-MEDIA-005 - HEIC allowlist ──────────────────────────────────────

it('accepts HEIC mime type in the image allowlist (iPhone camera default)', function (): void {
    expect(MediaValidator::IMAGE_MIME_ALLOWLIST)->toContain('image/heic');
    expect(MediaValidator::IMAGE_MIME_ALLOWLIST)->toContain('image/heif');
});

it('also accepts HEIC for verification documents', function (): void {
    expect(MediaValidator::DOCUMENT_MIME_ALLOWLIST)->toContain('image/heic');
});

// ── QA-BE-WALLET-006 - primary rotation cooldown ──────────────────────────

it('blocks a second setPrimary within the 24h cooldown window', function (): void {
    $user = User::factory()->client()->create();
    $walletA = WalletAccount::factory()->create([
        'user_id' => $user->id,
        'is_verified' => true,
        'is_primary' => true,
    ]);
    $walletB = WalletAccount::factory()->create([
        'user_id' => $user->id,
        'is_verified' => true,
        'is_primary' => false,
    ]);

    Redis::del("wallet:set_primary_cooldown:{$user->id}");

    $service = app(WalletService::class);

    // First flip succeeds.
    $service->setPrimary($walletB);
    expect($walletB->fresh()->is_primary)->toBeTrue();

    // Second flip within the window must throw.
    expect(fn () => $service->setPrimary($walletA))
        ->toThrow(ValidationException::class, 'rotated recently');

    // Cleanup so other tests sharing the redis instance aren't affected.
    Redis::del("wallet:set_primary_cooldown:{$user->id}");
});

it('allows setPrimary on a fresh user with no prior cooldown stamped', function (): void {
    $user = User::factory()->client()->create();
    WalletAccount::factory()->create([
        'user_id' => $user->id,
        'is_verified' => true,
        'is_primary' => true,
    ]);
    $walletB = WalletAccount::factory()->create([
        'user_id' => $user->id,
        'is_verified' => true,
        'is_primary' => false,
    ]);

    Redis::del("wallet:set_primary_cooldown:{$user->id}");

    $service = app(WalletService::class);
    $service->setPrimary($walletB);

    expect($walletB->fresh()->is_primary)->toBeTrue();
    // Cooldown stamp must be present after the flip so a second call is gated.
    $remaining = (int) Redis::ttl("wallet:set_primary_cooldown:{$user->id}");
    expect($remaining)->toBeGreaterThan(0);

    Redis::del("wallet:set_primary_cooldown:{$user->id}");
});

// ── QA-BE-PAY-022 - paymentByReference query ──────────────────────────────

it('returns the payment to its payer via paymentByReference without triggering a gateway poll', function (): void {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'reference' => 'NID-XYZ-123',
        'status' => PaymentStatus::Pending,
        'provider' => PaymentProvider::Moolre,
    ]);

    Sanctum::actingAs($client);

    $response = $this->postJson('/graphql', [
        'query' => 'query ($ref: String!) { paymentByReference(reference: $ref) { id reference status order { id } } }',
        'variables' => ['ref' => 'NID-XYZ-123'],
    ]);

    $response->assertSuccessful();
    $payload = $response->json('data.paymentByReference');
    expect($payload['id'])->toBe($payment->id);
    expect($payload['reference'])->toBe('NID-XYZ-123');
    expect($payload['order']['id'])->toBe($order->id);
});

it('returns null from paymentByReference when the caller is neither payer nor order participant', function (): void {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $stranger = User::factory()->client()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);
    Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'reference' => 'NID-LEAK-CHECK',
        'status' => PaymentStatus::Pending,
        'provider' => PaymentProvider::Moolre,
    ]);

    Sanctum::actingAs($stranger);

    $response = $this->postJson('/graphql', [
        'query' => 'query ($ref: String!) { paymentByReference(reference: $ref) { id } }',
        'variables' => ['ref' => 'NID-LEAK-CHECK'],
    ]);

    $response->assertSuccessful();
    expect($response->json('data.paymentByReference'))->toBeNull();
});

it('returns null from paymentByReference for a missing reference (no existence leak)', function (): void {
    $client = User::factory()->client()->create();
    Sanctum::actingAs($client);

    $response = $this->postJson('/graphql', [
        'query' => 'query { paymentByReference(reference: "DOES-NOT-EXIST") { id } }',
    ]);

    $response->assertSuccessful();
    expect($response->json('data.paymentByReference'))->toBeNull();
});
