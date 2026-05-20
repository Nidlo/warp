<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Media\ImageKitService;
use App\Services\Order\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeOrderWithRefs(array $publicIds, OrderStatus $status = OrderStatus::Pending): Order
{
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => $status->value,
        'blueprint' => [
            'garment_type' => 'Kaba and Slit',
            'reference_images' => array_map(fn ($id) => "https://nidlo.test/refs/{$id}", $publicIds),
            'reference_image_public_ids' => $publicIds,
        ],
    ]);
}

it('deletes ImageKit assets for reference images removed in an UpdateOrder', function () {
    $order = makeOrderWithRefs(['keep-1', 'drop-1', 'drop-2']);

    $deletedIds = [];
    $imageKit = Mockery::mock(ImageKitService::class);
    $imageKit->shouldReceive('delete')->andReturnUsing(function (string $publicId) use (&$deletedIds) {
        $deletedIds[] = $publicId;

        return true;
    });
    app()->instance(ImageKitService::class, $imageKit);

    $response = $this->actingAs($order->designer, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($input: UpdateOrderInput!) {
            updateOrder(input: $input) { id }
        }',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'referenceImages' => ['https://nidlo.test/refs/keep-1'],
                'referenceImagePublicIds' => ['keep-1'],
            ],
        ],
    ]);
    $response->assertOk();
    expect($response->json('errors'))->toBeNull();
    expect($deletedIds)->toEqualCanonicalizing(['drop-1', 'drop-2']);
});

it('keeps every reference when none were removed', function () {
    $order = makeOrderWithRefs(['a', 'b']);

    $imageKit = Mockery::mock(ImageKitService::class);
    $imageKit->shouldNotReceive('delete');
    app()->instance(ImageKitService::class, $imageKit);

    $this->actingAs($order->designer, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($input: UpdateOrderInput!) {
            updateOrder(input: $input) { id }
        }',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'referenceImages' => [
                    'https://nidlo.test/refs/a',
                    'https://nidlo.test/refs/b',
                ],
                'referenceImagePublicIds' => ['a', 'b'],
            ],
        ],
    ])->assertOk();
});

it('releases every reference image from ImageKit when the order is cancelled', function () {
    $order = makeOrderWithRefs(['ref-1', 'ref-2', 'ref-3'], OrderStatus::Confirmed);

    $deletedIds = [];
    $imageKit = Mockery::mock(ImageKitService::class);
    $imageKit->shouldReceive('delete')->andReturnUsing(function (string $publicId) use (&$deletedIds) {
        $deletedIds[] = $publicId;

        return true;
    });
    app()->instance(ImageKitService::class, $imageKit);

    app(OrderService::class)->cancelOrder($order->fresh(), $order->designer, 'Test cancel');

    expect($deletedIds)->toEqualCanonicalizing(['ref-1', 'ref-2', 'ref-3']);
});

it('does not crash on cancel when no publicIds were stored (legacy rows)', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed->value,
        'blueprint' => [
            'garment_type' => 'Kaba and Slit',
            // Legacy shape: reference_images present, no publicIds yet.
            'reference_images' => ['https://nidlo.test/refs/legacy-1'],
        ],
    ]);

    $imageKit = Mockery::mock(ImageKitService::class);
    $imageKit->shouldNotReceive('delete');
    app()->instance(ImageKitService::class, $imageKit);

    // Must not throw - the order cancels fine; the legacy reference
    // can't be cleaned up retroactively but the operation completes.
    app(OrderService::class)->cancelOrder($order, $order->designer, 'legacy');

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled);
});
