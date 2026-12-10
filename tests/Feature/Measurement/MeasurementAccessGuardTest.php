<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\Measurement;
use App\Models\Order;
use App\Models\User;
use App\Services\Measurement\MeasurementAccessGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function guardDesigner(): User
{
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    return $designer->refresh();
}

it('allows attaching the designer\'s own measurement', function () {
    $designer = guardDesigner();
    $measurement = Measurement::factory()->create(['user_id' => $designer->id]);
    $guard = app(MeasurementAccessGuard::class);

    // assertCanAttach throws on rejection; reaching the assertion below
    // proves it accepted.
    $guard->assertCanAttach($designer, $measurement->id, [
        'client_id' => null,
        'client_phone' => null,
    ]);
    expect(true)->toBeTrue();
});

it('allows attaching the linked client\'s measurement once the client has ordered from the designer', function () {
    $designer = guardDesigner();
    $client = User::factory()->client()->create();
    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'is_internal' => false,
    ]);
    $measurement = Measurement::factory()->create(['user_id' => $client->id]);
    $guard = app(MeasurementAccessGuard::class);

    $guard->assertCanAttach($designer, $measurement->id, [
        'client_id' => $client->id,
        'client_phone' => null,
    ]);
    expect(true)->toBeTrue();
});

it('rejects the linked client\'s measurement when only the designer\'s own internal orders link them', function () {
    $designer = guardDesigner();
    $client = User::factory()->client()->create();
    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'is_internal' => true,
    ]);
    $measurement = Measurement::factory()->create(['user_id' => $client->id]);

    expect(fn () => app(MeasurementAccessGuard::class)->assertCanAttach($designer, $measurement->id, [
        'client_id' => $client->id,
        'client_phone' => null,
    ]))->toThrow(ValidationException::class);
});

it('allows attaching a pending measurement that matches the order\'s client_phone', function () {
    $designer = guardDesigner();
    $measurement = Measurement::factory()->pending('+233241234567')->create();
    $guard = app(MeasurementAccessGuard::class);

    $guard->assertCanAttach($designer, $measurement->id, [
        'client_id' => null,
        'client_phone' => '+233241234567',
    ]);
    expect(true)->toBeTrue();
});

it('rejects a measurement that belongs to an unrelated third party', function () {
    $designer = guardDesigner();
    $stranger = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $stranger->id]);
    $guard = app(MeasurementAccessGuard::class);

    $guard->assertCanAttach($designer, $measurement->id, [
        'client_id' => null,
        'client_phone' => null,
    ]);
})->throws(ValidationException::class, "isn't yours to attach");

it('rejects a pending measurement whose phone does NOT match the order\'s client_phone', function () {
    $designer = guardDesigner();
    $measurement = Measurement::factory()->pending('+233241111111')->create();
    $guard = app(MeasurementAccessGuard::class);

    $guard->assertCanAttach($designer, $measurement->id, [
        'client_id' => null,
        'client_phone' => '+233242222222',
    ]);
})->throws(ValidationException::class, "isn't yours to attach");

it('rejects a measurement id that does not exist', function () {
    $designer = guardDesigner();
    $guard = app(MeasurementAccessGuard::class);

    $guard->assertCanAttach($designer, '00000000-0000-0000-0000-000000000000', [
        'client_id' => null,
        'client_phone' => null,
    ]);
})->throws(ValidationException::class, 'could not be found');

it('no-ops when measurementId is null (detaching is always allowed)', function () {
    $designer = guardDesigner();
    $guard = app(MeasurementAccessGuard::class);

    $guard->assertCanAttach($designer, null, [
        'client_id' => null,
        'client_phone' => null,
    ]);
    expect(true)->toBeTrue();
});

it('integrates with CreateInternalOrder - rejects unrelated measurement at the mutation boundary', function () {
    $designer = guardDesigner();
    $stranger = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $stranger->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateInternalOrderInput!) {
                createInternalOrder(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'garmentType' => 'kaba_and_slit',
                'budgetMin' => 10000,
                'budgetMax' => 20000,
                'deadline' => now()->addDays(30)->toIso8601String(),
                'measurementId' => $measurement->id,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
    expect(Order::query()->where('designer_id', $designer->id)->count())->toBe(0);
});

it('integrates with CreateInternalOrder - accepts the designer\'s own measurement (no client)', function () {
    $designer = guardDesigner();
    $measurement = Measurement::factory()->create(['user_id' => $designer->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateInternalOrderInput!) {
                createInternalOrder(input: $input) {
                    id
                    measurementId
                }
            }
        ',
        'variables' => [
            'input' => [
                'garmentType' => 'kaba_and_slit',
                'budgetMin' => 10000,
                'budgetMax' => 20000,
                'deadline' => now()->addDays(30)->toIso8601String(),
                'measurementId' => $measurement->id,
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.createInternalOrder.measurementId'))->toBe($measurement->id);
});
