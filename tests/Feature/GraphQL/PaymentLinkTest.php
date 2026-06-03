<?php

declare(strict_types=1);

use App\Enums\PaymentScheduleStage;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\PaymentLink;
use App\Models\PaymentScheduleItem;
use App\Models\User;
use App\Models\WalletAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * BE-NIDLO-PAY-LINK-01 - designer-issued shareable payment links.
 *
 * Slice 2: link creation, wallet gating, ownership, schedule-derived
 * amount, revoke, token lookup. Slice 3 will add the unauthenticated
 * receive flow + throttling on top of these primitives.
 */
function linkOrder(User $designer, array $attrs = []): Order
{
    $client = User::factory()->client()->create();

    return Order::factory()->create(array_merge([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 200_000,
    ], $attrs));
}

function designerWithWallet(): User
{
    $designer = User::factory()->designer()->create();
    WalletAccount::factory()->primary()->create(['user_id' => $designer->id]);

    return $designer;
}

function createLink(User $actor, array $input): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($actor, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreatePaymentLink($input: CreatePaymentLinkInput!) {
                createPaymentLink(input: $input) {
                    id orderId scheduleItemId label amountPesewas token status statusLabel
                }
            }
        ',
        'variables' => ['input' => $input],
    ]);
}

it('rejects designers with no wallet account when creating a link', function () {
    $designer = User::factory()->designer()->create();
    $order = linkOrder($designer);

    $response = createLink($designer, ['orderId' => $order->id, 'fullBalance' => true]);
    $validation = $response->json('errors.0.extensions.validation');

    expect($validation['wallet'][0])->toContain('Add a payout wallet');
    expect(PaymentLink::count())->toBe(0);
});

it('refuses non-designer callers', function () {
    $designer = designerWithWallet();
    $stranger = designerWithWallet();
    $order = linkOrder($designer);

    $response = createLink($stranger, ['orderId' => $order->id, 'fullBalance' => true]);
    $validation = $response->json('errors.0.extensions.validation');

    expect($validation['orderId'][0])->toContain('Only the designer');
});

it('refuses when the order has no confirmed_price', function () {
    $designer = designerWithWallet();
    $order = linkOrder($designer, ['confirmed_price' => null]);

    $response = createLink($designer, ['orderId' => $order->id, 'fullBalance' => true]);
    $validation = $response->json('errors.0.extensions.validation');

    expect($validation['orderId'][0])->toContain('confirmed price');
});

it('rejects input that gives both scheduleItemId and fullBalance, or neither', function () {
    $designer = designerWithWallet();
    $order = linkOrder($designer);
    $item = PaymentScheduleItem::factory()
        ->percent(5_000, PaymentScheduleStage::AtConfirmation)
        ->create(['order_id' => $order->id]);

    $both = createLink($designer, [
        'orderId' => $order->id,
        'scheduleItemId' => $item->id,
        'fullBalance' => true,
    ]);
    expect($both->json('errors.0.extensions.validation')['input'][0])
        ->toContain('exactly one');

    $neither = createLink($designer, ['orderId' => $order->id]);
    expect($neither->json('errors.0.extensions.validation')['input'][0])
        ->toContain('exactly one');
});

it('rejects a scheduleItemId that does not belong to the order', function () {
    $designer = designerWithWallet();
    $orderA = linkOrder($designer);
    $orderB = linkOrder($designer);
    $itemB = PaymentScheduleItem::factory()
        ->percent(5_000, PaymentScheduleStage::AtConfirmation)
        ->create(['order_id' => $orderB->id]);

    $response = createLink($designer, [
        'orderId' => $orderA->id,
        'scheduleItemId' => $itemB->id,
    ]);
    $validation = $response->json('errors.0.extensions.validation');

    expect($validation['scheduleItemId'][0])->toContain('not on this order');
});

it('issues a link with amount derived from a percentage schedule item', function () {
    $designer = designerWithWallet();
    $order = linkOrder($designer, ['confirmed_price' => 200_000]);
    $item = PaymentScheduleItem::factory()
        ->percent(5_000, PaymentScheduleStage::AtConfirmation)
        ->create(['order_id' => $order->id]);

    $response = createLink($designer, [
        'orderId' => $order->id,
        'scheduleItemId' => $item->id,
    ]);
    $data = $response->json('data.createPaymentLink');

    expect($data['amountPesewas'])->toBe(100_000) // 50% of 200_000
        ->and($data['scheduleItemId'])->toBe($item->id)
        ->and($data['label'])->toBe('Deposit')
        ->and(strlen($data['token']))->toBeGreaterThan(40)
        ->and($data['status'])->toBe('active');
});

it('issues a link for the full outstanding balance and uses a sensible label', function () {
    $designer = designerWithWallet();
    $order = linkOrder($designer, ['confirmed_price' => 150_000]);

    $response = createLink($designer, [
        'orderId' => $order->id,
        'fullBalance' => true,
    ]);
    $data = $response->json('data.createPaymentLink');

    expect($data['amountPesewas'])->toBe(150_000)
        ->and($data['scheduleItemId'])->toBeNull()
        ->and($data['label'])->toBe('Full balance');
});

it('refuses full-balance links when nothing is outstanding', function () {
    $designer = designerWithWallet();
    $order = linkOrder($designer, ['confirmed_price' => 100_000]);
    // Mark the full price paid via a successful Payment.
    \App\Models\Payment::factory()->success()->create([
        'order_id' => $order->id,
        'amount' => 100_000,
    ]);

    $response = createLink($designer, [
        'orderId' => $order->id,
        'fullBalance' => true,
    ]);
    $validation = $response->json('errors.0.extensions.validation');

    expect($validation['fullBalance'][0])->toContain('Nothing outstanding');
});

it('revokes an active link and is a no-op for already-revoked links', function () {
    $designer = designerWithWallet();
    $order = linkOrder($designer);
    $link = PaymentLink::factory()->create([
        'order_id' => $order->id,
        'amount_pesewas' => 50_000,
    ]);

    $response = test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation Rev($id: ID!) {
                revokePaymentLink(linkId: $id) { id status statusLabel }
            }
        ',
        'variables' => ['id' => $link->id],
    ]);

    expect($response->json('data.revokePaymentLink.status'))->toBe('revoked');

    // Calling again -> still revoked, no error.
    $again = test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation Rev($id: ID!) { revokePaymentLink(linkId: $id) { status } }',
        'variables' => ['id' => $link->id],
    ]);
    expect($again->json('data.revokePaymentLink.status'))->toBe('revoked');
});

it('refuses revoke from a non-designer', function () {
    $designer = designerWithWallet();
    $other = designerWithWallet();
    $order = linkOrder($designer);
    $link = PaymentLink::factory()->create(['order_id' => $order->id]);

    $response = test()->actingAs($other, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation Rev($id: ID!) { revokePaymentLink(linkId: $id) { status } }',
        'variables' => ['id' => $link->id],
    ]);

    expect($response->json('errors.0.extensions.validation')['linkId'][0])
        ->toContain('Only the designer');
});

it('looks up an active link by its token', function () {
    $designer = designerWithWallet();
    $order = linkOrder($designer);
    $link = PaymentLink::factory()->create([
        'order_id' => $order->id,
        'amount_pesewas' => 75_000,
    ]);

    $response = test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query L($t: String!) {
                paymentLinkByToken(token: $t) {
                    id orderId amountPesewas status
                }
            }
        ',
        'variables' => ['t' => $link->token],
    ]);

    expect($response->json('data.paymentLinkByToken.id'))->toBe($link->id)
        ->and($response->json('data.paymentLinkByToken.amountPesewas'))->toBe(75_000);
});

it('exposes the designer display name on the looked-up link (for /pay OG metadata)', function () {
    $designer = designerWithWallet();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'display_name' => 'Adwoa Studio',
    ]);
    $order = linkOrder($designer);
    $link = PaymentLink::factory()->create(['order_id' => $order->id]);

    $response = test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query L($t: String!) {
                paymentLinkByToken(token: $t) { id designerDisplayName }
            }
        ',
        'variables' => ['t' => $link->token],
    ]);

    expect($response->json('data.paymentLinkByToken.designerDisplayName'))
        ->toBe('Adwoa Studio');
});

it('falls back to the designer first + last name when display_name is empty', function () {
    $designer = User::factory()->designer()->create([
        'first_name' => 'Ama',
        'last_name' => 'Boateng',
    ]);
    WalletAccount::factory()->primary()->create(['user_id' => $designer->id]);
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'display_name' => null,
    ]);
    $order = linkOrder($designer);
    $link = PaymentLink::factory()->create(['order_id' => $order->id]);

    $response = test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query L($t: String!) {
                paymentLinkByToken(token: $t) { designerDisplayName }
            }
        ',
        'variables' => ['t' => $link->token],
    ]);

    expect($response->json('data.paymentLinkByToken.designerDisplayName'))
        ->toBe('Ama Boateng');
});

it('returns null for unknown tokens', function () {
    $designer = designerWithWallet();

    $response = test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => 'query L($t: String!) { paymentLinkByToken(token: $t) { id } }',
        'variables' => ['t' => 'not-a-real-token'],
    ]);

    expect($response->json('data.paymentLinkByToken'))->toBeNull();
});

it('exposes paymentLinks on the Order type', function () {
    $designer = designerWithWallet();
    $order = linkOrder($designer);
    PaymentLink::factory()->create(['order_id' => $order->id]);
    PaymentLink::factory()->revoked()->create(['order_id' => $order->id]);

    $response = test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query O($id: ID!) {
                order(id: $id) {
                    id
                    paymentLinks { id status }
                }
            }
        ',
        'variables' => ['id' => $order->id],
    ]);

    expect($response->json('data.order.paymentLinks'))->toHaveCount(2);
});

it('allows UNAUTHENTICATED callers to look up a link by token (Slice 3a public access)', function () {
    $designer = designerWithWallet();
    $order = linkOrder($designer);
    $link = PaymentLink::factory()->create([
        'order_id' => $order->id,
        'amount_pesewas' => 90_000,
        'label' => 'Final balance',
    ]);

    // Note the absence of actingAs() - this is the anonymous public path.
    $response = test()->postJson('/graphql', [
        'query' => '
            query L($t: String!) {
                paymentLinkByToken(token: $t) {
                    id orderId label amountPesewas status
                }
            }
        ',
        'variables' => ['t' => $link->token],
    ]);

    $response->assertSuccessful();
    expect($response->json('data.paymentLinkByToken.id'))->toBe($link->id)
        ->and($response->json('data.paymentLinkByToken.label'))->toBe('Final balance')
        ->and($response->json('data.paymentLinkByToken.amountPesewas'))->toBe(90_000)
        ->and($response->json('data.paymentLinkByToken.status'))->toBe('active');
});

it('throttles unauthenticated lookups per IP', function () {
    // The named limiter caps at 60/min/IP. Tip it just over and confirm
    // Lighthouse short-circuits with a throttle error.
    \Illuminate\Support\Facades\RateLimiter::clear('plink-ip:127.0.0.1');

    $designer = designerWithWallet();
    $order = linkOrder($designer);
    $link = PaymentLink::factory()->create(['order_id' => $order->id]);

    $payload = [
        'query' => 'query L($t: String!) { paymentLinkByToken(token: $t) { id } }',
        'variables' => ['t' => $link->token],
    ];

    // First 60 should pass.
    for ($i = 0; $i < 60; $i++) {
        $response = test()->postJson('/graphql', $payload);
        $response->assertSuccessful();
    }

    // 61st request - same IP, but a DIFFERENT token so the per-token
    // limit doesn't pre-empt the per-IP limit we're testing.
    $other = PaymentLink::factory()->create(['order_id' => $order->id]);
    $blocked = test()->postJson('/graphql', [
        'query' => 'query L($t: String!) { paymentLinkByToken(token: $t) { id } }',
        'variables' => ['t' => $other->token],
    ]);

    expect($blocked->json('errors.0.message'))->toContain('Rate limit');
});
