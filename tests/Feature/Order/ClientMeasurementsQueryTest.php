<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\Measurement;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

$clientMeasurementsQuery = '
    query ($clientId: ID!) {
        clientMeasurements(clientId: $clientId) {
            id
            label
            unit
            data
            source
            isDefault
        }
    }
';

it('allows designer with order relationship to fetch client measurements', function () use ($clientMeasurementsQuery) {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $client = User::factory()->client()->create();

    // Create measurements for the client
    $default = Measurement::factory()->default()->create(['user_id' => $client->id, 'label' => 'Default Profile']);
    $secondary = Measurement::factory()->create(['user_id' => $client->id, 'label' => 'Casual Profile']);

    // Create an order linking designer and client
    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $clientMeasurementsQuery,
        'variables' => ['clientId' => $client->id],
    ]);

    $response->assertOk();
    $data = $response->json('data.clientMeasurements');
    expect($data)->toHaveCount(2)
        ->and($data[0]['isDefault'])->toBeTrue() // default first (ordered by is_default desc)
        ->and($data[0]['label'])->toBe('Default Profile');
});

it('denies designer without order relationship', function () use ($clientMeasurementsQuery) {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $client = User::factory()->client()->create();

    Measurement::factory()->create(['user_id' => $client->id]);

    // No order linking them
    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $clientMeasurementsQuery,
        'variables' => ['clientId' => $client->id],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull()
        ->and($response->json('data.clientMeasurements'))->toBeNull();
});

it('denies non-designer from fetching client measurements', function () use ($clientMeasurementsQuery) {
    $regularUser = User::factory()->client()->create();
    $otherClient = User::factory()->client()->create();
    Measurement::factory()->create(['user_id' => $otherClient->id]);

    $response = $this->actingAs($regularUser, 'sanctum')->postJson('/graphql', [
        'query' => $clientMeasurementsQuery,
        'variables' => ['clientId' => $otherClient->id],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull()
        ->and($response->json('data.clientMeasurements'))->toBeNull();
});

it('returns measurements with default profile first', function () use ($clientMeasurementsQuery) {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $client = User::factory()->client()->create();

    // Create non-default first, then default
    Measurement::factory()->create(['user_id' => $client->id, 'label' => 'Casual', 'is_default' => false]);
    Measurement::factory()->create(['user_id' => $client->id, 'label' => 'My Default', 'is_default' => true]);

    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 25000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $clientMeasurementsQuery,
        'variables' => ['clientId' => $client->id],
    ]);

    $response->assertOk();
    $data = $response->json('data.clientMeasurements');
    expect($data[0]['label'])->toBe('My Default')
        ->and($data[0]['isDefault'])->toBeTrue();
});
