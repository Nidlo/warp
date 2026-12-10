<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\DesignerProfile;
use App\Models\Measurement;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

$clientMeasurementsQuery = '
    query ($clientId: ID!) {
        clientMeasurements(clientId: $clientId) {
            id
            label
            dataMm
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

it('denies a designer whose only link to the client is their own internal order', function () use ($clientMeasurementsQuery) {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $victim = User::factory()->client()->create();
    Measurement::factory()->create(['user_id' => $victim->id]);
    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $victim->id,
        'is_internal' => true,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $clientMeasurementsQuery,
        'variables' => ['clientId' => $victim->id],
    ]);

    expect($response->json('data.clientMeasurements'))->toBeNull()
        ->and($response->json('errors'))->not->toBeNull();
});

it('refuses to link a stranger to an internal order by user id, leaking nothing', function () {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $stranger = User::factory()->client()->create([
        'phone' => '+233241112233',
        'email' => 'stranger@example.com',
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($input: CreateInternalOrderInput!) {
            createInternalOrder(input: $input) { id clientPhone }
        }',
        'variables' => ['input' => [
            'clientId' => $stranger->id,
            'garmentType' => 'kaba_and_slit',
            'budgetMin' => 10000,
            'budgetMax' => 20000,
            'deadline' => now()->addDays(30)->toIso8601String(),
        ]],
    ]);

    expect($response->json('errors.0.extensions.validation.clientId'))->not->toBeNull();
    expect(Order::query()->where('designer_id', $designer->id)->count())->toBe(0);
});

it('links an account matched by phone without copying its email onto the order', function () {
    Cache::forget('active_countries');
    Country::create([
        'name' => 'Ghana',
        'iso2' => 'GH',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'is_active' => true,
        'phone_digits' => 10,
        'phone_starts_with_zero' => true,
    ]);
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $client = User::factory()->client()->create([
        'phone' => '+233241234567',
        'email' => 'private@example.com',
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($input: CreateInternalOrderInput!) {
            createInternalOrder(input: $input) { id clientId }
        }',
        'variables' => ['input' => [
            'clientPhone' => '+233241234567',
            'garmentType' => 'kaba_and_slit',
            'budgetMin' => 10000,
            'budgetMax' => 20000,
            'deadline' => now()->addDays(30)->toIso8601String(),
        ]],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $order = Order::query()->findOrFail($response->json('data.createInternalOrder.id'));
    expect($order->client_id)->toBe($client->id)
        ->and($order->client_email)->toBeNull();
});
