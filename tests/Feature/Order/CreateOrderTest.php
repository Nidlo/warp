<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\Measurement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(\Database\Seeders\BlueprintOptionSeeder::class);
});

function validBlueprintInput(): array
{
    return [
        'garment_type' => 'dress',
        'occasion' => 'wedding',
        'design_details' => [
            'neckline' => 'v_neck',
            'sleeve_style' => 'long',
            'length' => 'floor',
            'fit' => 'fitted',
        ],
        'fabric_type' => 'lace',
    ];
}

function createOrderMutation(): string
{
    return '
        mutation ($input: CreateOrderInput!) {
            createOrder(input: $input) {
                id
                clientId
                designerId
                status
                budgetMin
                budgetMax
                isRush
            }
        }
    ';
}

it('creates an order with a valid blueprint', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'is_accepting_orders' => true,
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => createOrderMutation(),
        'variables' => [
            'input' => [
                'designerId' => $designer->id,
                'blueprint' => validBlueprintInput(),
                'budgetMin' => 15000,
                'budgetMax' => 50000,
                'deadline' => now()->addDays(14)->toDateString(),
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $data = $response->json('data.createOrder');
    expect($data['clientId'])->toBe($client->id);
    expect($data['designerId'])->toBe($designer->id);
    expect($data['status'])->toBe('pending');
    expect($data['budgetMin'])->toBe(15000);
    expect($data['budgetMax'])->toBe(50000);
    expect($data['isRush'])->toBeFalse();
});

it('rejects order with invalid blueprint (missing garment type)', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'is_accepting_orders' => true,
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => createOrderMutation(),
        'variables' => [
            'input' => [
                'designerId' => $designer->id,
                'blueprint' => [
                    'occasion' => 'wedding',
                    'fabric_type' => 'lace',
                ],
                'budgetMin' => 15000,
                'budgetMax' => 50000,
                'deadline' => now()->addDays(14)->toDateString(),
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('rejects order to non-existent designer', function () {
    $client = User::factory()->client()->create();

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => createOrderMutation(),
        'variables' => [
            'input' => [
                'designerId' => '00000000-0000-0000-0000-000000000000',
                'blueprint' => validBlueprintInput(),
                'budgetMin' => 15000,
                'budgetMax' => 50000,
                'deadline' => now()->addDays(14)->toDateString(),
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('rejects order with measurement not owned by client', function () {
    $client = User::factory()->client()->create();
    $other = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'is_accepting_orders' => true,
    ]);
    $measurement = Measurement::factory()->create(['user_id' => $other->id]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => createOrderMutation(),
        'variables' => [
            'input' => [
                'designerId' => $designer->id,
                'measurementId' => $measurement->id,
                'blueprint' => validBlueprintInput(),
                'budgetMin' => 15000,
                'budgetMax' => 50000,
                'deadline' => now()->addDays(14)->toDateString(),
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('auto-sets rush flag when deadline is less than 7 days', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'is_accepting_orders' => true,
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => createOrderMutation(),
        'variables' => [
            'input' => [
                'designerId' => $designer->id,
                'blueprint' => validBlueprintInput(),
                'budgetMin' => 15000,
                'budgetMax' => 50000,
                'deadline' => now()->addDays(4)->toDateString(),
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.createOrder.isRush'))->toBeTrue();
});

it('requires authentication to create an order', function () {
    $response = $this->postJson('/graphql', [
        'query' => createOrderMutation(),
        'variables' => [
            'input' => [
                'designerId' => '00000000-0000-0000-0000-000000000000',
                'blueprint' => validBlueprintInput(),
                'budgetMin' => 15000,
                'budgetMax' => 50000,
                'deadline' => now()->addDays(14)->toDateString(),
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('rejects an order to a paused designer (BE-NIDLO-ORDER-07)', function () {
    // The pause flag is server-enforced, NOT just UI - a determined client
    // who deep-links the create-order route with a known designerId still
    // gets bounced. Pre-beta blocker.
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'is_accepting_orders' => false,
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => createOrderMutation(),
        'variables' => [
            'input' => [
                'designerId' => $designer->id,
                'blueprint' => validBlueprintInput(),
                'budgetMin' => 15000,
                'budgetMax' => 50000,
                'deadline' => now()->addDays(14)->toDateString(),
            ],
        ],
    ]);

    $response->assertOk();
    $errors = $response->json('errors');
    expect($errors)->not->toBeEmpty();
    expect(collect($errors)->pluck('message')->first())
        ->toContain('not currently accepting orders');

    // No order row was written.
    expect(\App\Models\Order::query()->count())->toBe(0);
});

it('also rejects when the designer is referenced by slug instead of UUID', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'slug' => 'paused-designer-test',
        'is_accepting_orders' => false,
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => createOrderMutation(),
        'variables' => [
            'input' => [
                'designerId' => 'paused-designer-test',
                'blueprint' => validBlueprintInput(),
                'budgetMin' => 15000,
                'budgetMax' => 50000,
                'deadline' => now()->addDays(14)->toDateString(),
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeEmpty();
    expect(\App\Models\Order::query()->count())->toBe(0);
});

it('lets a designer with a client profile order from another designer', function () {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);
    $designer->clientProfile()->create();
    $other = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $other->id, 'is_accepting_orders' => true]);

    $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => createOrderMutation(),
        'variables' => ['input' => [
            'designerId' => $other->id,
            'blueprint' => validBlueprintInput(),
            'budgetMin' => 15000,
            'budgetMax' => 50000,
            'deadline' => now()->addDays(14)->toDateString(),
        ]],
    ])->assertJsonMissingPath('errors')
        ->assertJsonPath('data.createOrder.clientId', $designer->id);
});

it('refuses an order from your own designer profile', function () {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);
    $designer->clientProfile()->create();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => createOrderMutation(),
        'variables' => ['input' => [
            'designerId' => $designer->id,
            'blueprint' => validBlueprintInput(),
            'budgetMin' => 15000,
            'budgetMax' => 50000,
            'deadline' => now()->addDays(14)->toDateString(),
        ]],
    ]);

    expect($response->json('errors.0.extensions.validation.designerId.0'))->toBe(\App\Models\Order::SELF_ORDER_MESSAGE)
        ->and(\App\Models\Order::query()->count())->toBe(0);
});
