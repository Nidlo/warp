<?php

declare(strict_types=1);

use App\Models\Order;
use App\Models\OrderGarmentEase;
use App\Models\User;
use App\Services\Order\GarmentEaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('upserts an ease entry on the (order, section, field) tuple', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);
    $service = app(GarmentEaseService::class);

    $first = $service->setEase(
        order: $order,
        section: 'upper_body',
        field: 'bust',
        deltaMm: 25,
        note: 'extra room',
        createdBy: $designer,
    );

    $second = $service->setEase(
        order: $order,
        section: 'upper_body',
        field: 'bust',
        deltaMm: 30,
        note: 'more room',
        createdBy: $designer,
    );

    expect($second->id)->toBe($first->id); // same row, upserted
    expect($second->delta_mm)->toBe(30);
    expect($second->note)->toBe('more room');
    expect($order->garmentEases()->count())->toBe(1);
});

it('clears an ease entry', function () {
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create(['designer_id' => $designer->id]);
    $service = app(GarmentEaseService::class);

    $service->setEase($order, 'upper_body', 'bust', 25, null, $designer);
    expect($order->garmentEases()->count())->toBe(1);

    $deleted = $service->clearEase($order, 'upper_body', 'bust');
    expect($deleted)->toBeTrue();
    expect($order->garmentEases()->count())->toBe(0);
});

it('rejects unknown sections and fields (S-05 input validation)', function () {
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create(['designer_id' => $designer->id]);
    $service = app(GarmentEaseService::class);

    expect(fn () => $service->setEase(
        $order,
        'made_up_section',
        'bust',
        25,
        null,
        $designer,
    ))->toThrow(\Illuminate\Validation\ValidationException::class);

    expect(fn () => $service->setEase(
        $order,
        'upper_body',
        'made_up_field',
        25,
        null,
        $designer,
    ))->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('converts inches input to mm via setEaseFromUnit', function () {
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create(['designer_id' => $designer->id]);
    $service = app(GarmentEaseService::class);

    $ease = $service->setEaseFromUnit(
        order: $order,
        section: 'upper_body',
        field: 'bust',
        delta: 1.0, // 1 inch
        unit: 'inches',
        note: null,
        createdBy: $designer,
    );

    // 1″ = 2.54cm × 10 = 25.4mm → rounds to 25
    expect($ease->delta_mm)->toBe(25);
});

it('cascades deletes when the parent order is deleted', function () {
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create(['designer_id' => $designer->id]);
    $service = app(GarmentEaseService::class);

    $service->setEase($order, 'upper_body', 'bust', 25, null, $designer);
    $easeId = $order->garmentEases()->first()->id;

    $order->forceDelete();
    expect(OrderGarmentEase::find($easeId))->toBeNull();
});

// ───────────────────────── GraphQL surface ─────────────────────────

it('exposes setOrderGarmentEase mutation to the assigned designer', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: SetOrderGarmentEaseInput!) {
                setOrderGarmentEase(input: $input) {
                    id
                    section
                    field
                    deltaMm
                    note
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'section' => 'upper_body',
                'field' => 'bust',
                'deltaMm' => 25,
                'note' => 'extra room',
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.setOrderGarmentEase.deltaMm'))->toBe(25);
});

it('rejects setOrderGarmentEase from the client (only designer can set ease)', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: SetOrderGarmentEaseInput!) {
                setOrderGarmentEase(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'section' => 'upper_body',
                'field' => 'bust',
                'deltaMm' => 25,
            ],
        ],
    ]);

    expect($response->json('errors'))->not->toBeNull();
});

it('rejects setOrderGarmentEase from a third-party user', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $intruder = User::factory()->client()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    $response = $this->actingAs($intruder, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: SetOrderGarmentEaseInput!) {
                setOrderGarmentEase(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'section' => 'upper_body',
                'field' => 'bust',
                'deltaMm' => 25,
            ],
        ],
    ]);

    expect($response->json('errors'))->not->toBeNull();
});

it('clearOrderGarmentEase removes the row and returns true', function () {
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create(['designer_id' => $designer->id]);
    $service = app(GarmentEaseService::class);
    $service->setEase($order, 'upper_body', 'bust', 25, null, $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($orderId: ID!, $section: String!, $field: String!) {
                clearOrderGarmentEase(orderId: $orderId, section: $section, field: $field)
            }
        ',
        'variables' => [
            'orderId' => $order->id,
            'section' => 'upper_body',
            'field' => 'bust',
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.clearOrderGarmentEase'))->toBeTrue();
    expect($order->garmentEases()->count())->toBe(0);
});

it('order.garmentEases relationship is queryable via GraphQL', function () {
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create(['designer_id' => $designer->id]);
    $service = app(GarmentEaseService::class);
    $service->setEase($order, 'upper_body', 'bust', 25, 'breathe room', $designer);
    $service->setEase($order, 'lower_body', 'hips', 15, null, $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($id: ID!) {
                order(id: $id) {
                    id
                    garmentEases { section field deltaMm note }
                }
            }
        ',
        'variables' => ['id' => $order->id],
    ]);

    $response->assertOk();
    $eases = $response->json('data.order.garmentEases');
    expect($eases)->toHaveCount(2);
});

it('rejects an ease delta that would also need to be in deltaMm AND delta', function () {
    // Neither provided → input error
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create(['designer_id' => $designer->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: SetOrderGarmentEaseInput!) {
                setOrderGarmentEase(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'section' => 'upper_body',
                'field' => 'bust',
                // no deltaMm, no delta
            ],
        ],
    ]);

    expect($response->json('errors'))->not->toBeNull();
});
