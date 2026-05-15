<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\Measurement;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Measurement\MeasurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function pendingMeasurementData(): array
{
    return [
        'upper_body' => [
            'bust' => 91.4,
            'waist' => 72.0,
        ],
        'lower_body' => ['hips' => 100.0],
        'vertical' => ['full_height' => 170.0],
    ];
}

function makePendingTestDesigner(): User
{
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    return $designer->refresh();
}

it('createForPendingClient parks a measurement against a phone', function () {
    $service = app(MeasurementService::class);

    $measurement = $service->createForPendingClient(
        pendingClientPhone: '+233241234567',
        label: 'Walk-in Adwoa',
        unit: 'cm',
        data: pendingMeasurementData(),
    );

    expect($measurement->user_id)->toBeNull();
    expect($measurement->pending_client_phone)->toBe('+233241234567');
    expect($measurement->is_default)->toBeFalse();
    expect($measurement->data_mm['upper_body']['bust'])->toBe(914);
    expect($measurement->snapshots()->count())->toBe(1);
});

it('claimByPhone rebinds orphan rows to the user and clears the phone', function () {
    $service = app(MeasurementService::class);
    $service->createForPendingClient(
        pendingClientPhone: '+233241234567',
        label: 'Walk-in measurement',
        unit: 'cm',
        data: pendingMeasurementData(),
    );

    $user = User::factory()->client()->create(['phone' => '+233241234567']);
    $count = $service->claimByPhone($user);

    expect($count)->toBe(1);
    $claimed = Measurement::query()->where('user_id', $user->id)->first();
    expect($claimed)->not->toBeNull();
    expect($claimed->pending_client_phone)->toBeNull();
    expect($claimed->is_default)->toBeTrue();
});

it('claimByPhone ignores measurements for OTHER phones', function () {
    $service = app(MeasurementService::class);
    $service->createForPendingClient(
        pendingClientPhone: '+233241111111',
        label: 'Other client',
        unit: 'cm',
        data: pendingMeasurementData(),
    );

    $user = User::factory()->client()->create(['phone' => '+233242222222']);

    expect($service->claimByPhone($user))->toBe(0);
    expect(Measurement::query()->where('user_id', $user->id)->count())->toBe(0);
    expect(Measurement::query()->whereNull('user_id')->count())->toBe(1);
});

it('createMeasurement mutation rejects pendingClientPhone when the caller is a client', function () {
    $client = User::factory()->client()->create();

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'Spoofed walk-in',
                'unit' => 'cm',
                'data' => pendingMeasurementData(),
                'pendingClientPhone' => '+233241234567',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('createMeasurement mutation parks the row when the caller is a designer', function () {
    $designer = makePendingTestDesigner();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) { id label }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'Walk-in Akua',
                'unit' => 'cm',
                'data' => pendingMeasurementData(),
                'pendingClientPhone' => '+233241234567',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $parked = Measurement::query()->where('pending_client_phone', '+233241234567')->first();
    expect($parked)->not->toBeNull();
    expect($parked->user_id)->toBeNull();
    // The designer DID NOT get the measurement attached to their own
    // account - the row is unowned until claim.
    expect(Measurement::query()->where('user_id', $designer->id)->count())->toBe(0);
});

it('createMeasurement mutation accepts loose phone input via normalization', function () {
    // Ghana local format (leading-zero) is normalized to +233 E.164 by
    // PhoneValidationService::normalize - same lenient acceptance the
    // order-create flow already provides for client_phone.
    $designer = makePendingTestDesigner();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'Loose phone',
                'unit' => 'cm',
                'data' => pendingMeasurementData(),
                'pendingClientPhone' => '0241234567',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $row = Measurement::query()->where('pending_client_phone', '+233241234567')->first();
    expect($row)->not->toBeNull();
});

it('createMeasurement mutation rejects unparseable phone input', function () {
    $designer = makePendingTestDesigner();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateMeasurementInput!) {
                createMeasurement(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'label' => 'Unparseable',
                'unit' => 'cm',
                'data' => pendingMeasurementData(),
                'pendingClientPhone' => 'not-a-phone',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('AuthService::linkOrphansByPhone claims orders AND measurements atomically', function () {
    $measurementService = app(MeasurementService::class);
    $measurementService->createForPendingClient(
        pendingClientPhone: '+233241234567',
        label: 'Walk-in',
        unit: 'cm',
        data: pendingMeasurementData(),
    );

    $designer = makePendingTestDesigner();
    Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'client_phone' => '+233241234567',
        'client_name' => 'Walk-in',
        'is_internal' => true,
    ]);

    $user = User::factory()->client()->create(['phone' => '+233241234567']);
    $auth = app(AuthService::class);

    $result = $auth->linkOrphansByPhone($user);

    expect($result)->toBe(['orders' => 1, 'measurements' => 1]);
    expect(Order::query()->where('client_id', $user->id)->count())->toBe(1);
    expect(Measurement::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('linkOrphansByPhone is a no-op when the user has no phone', function () {
    $measurementService = app(MeasurementService::class);
    $measurementService->createForPendingClient(
        pendingClientPhone: '+233241234567',
        label: 'Walk-in',
        unit: 'cm',
        data: pendingMeasurementData(),
    );

    // Social-login user without a phone - common when signing in via Google
    // before adding a phone to the profile.
    $user = User::factory()->client()->create(['phone' => null]);
    $auth = app(AuthService::class);

    expect($auth->linkOrphansByPhone($user))->toBe(['orders' => 0, 'measurements' => 0]);
    expect(Measurement::query()->whereNull('user_id')->count())->toBe(1);
});

it('signing up via OTP claims parked measurements end-to-end', function () {
    $service = app(MeasurementService::class);
    $service->createForPendingClient(
        pendingClientPhone: '+233241234567',
        label: 'Walk-in',
        unit: 'cm',
        data: pendingMeasurementData(),
    );

    $auth = app(AuthService::class);
    $result = $auth->findOrCreateByPhone('+233241234567');

    expect($result['is_new'])->toBeTrue();
    expect($result['claimed'])->toBe(['orders' => 0, 'measurements' => 1]);
    expect(Measurement::query()->where('user_id', $result['user']->id)->count())->toBe(1);
    expect(Measurement::query()->whereNull('user_id')->count())->toBe(0);
});

it('findOrCreateByPhone returns claimed counts that the GraphQL resolver maps onto AuthPayload', function () {
    // The shape the GraphQL resolver (VerifyOtp / SocialLogin) reads to
    // populate AuthPayload.claimedOrdersCount + claimedMeasurementsCount.
    // The OTP surface itself is covered by AuthMutationsTest; this asserts
    // the new fields flow out of the service so the resolver mapping
    // ($authResult['claimed']['orders']) doesn't drift unnoticed.
    $designer = makePendingTestDesigner();
    $service = app(MeasurementService::class);
    $service->createForPendingClient(
        pendingClientPhone: '+233241234567',
        label: 'Walk-in measurement',
        unit: 'cm',
        data: pendingMeasurementData(),
    );
    Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'client_phone' => '+233241234567',
        'client_name' => 'Walk-in',
        'is_internal' => true,
    ]);

    $auth = app(AuthService::class);
    $result = $auth->findOrCreateByPhone('+233241234567');

    expect($result['is_new'])->toBeTrue();
    expect($result['claimed'])->toBe(['orders' => 1, 'measurements' => 1]);
});

it('findOrCreateBySocialProvider returns claimed counts when the social user has a matching phone', function () {
    // Social-login users only have a phone when they reused an existing
    // OTP-signup account (matched-by-email path or matched-by-provider).
    // The walk-in claim has to flow through the social return shape too,
    // otherwise the frontend's social-login toast silently drops the counts.
    $existingUser = User::factory()->client()->create(['phone' => '+233241234567']);
    $designer = makePendingTestDesigner();
    $service = app(MeasurementService::class);
    $service->createForPendingClient(
        pendingClientPhone: '+233241234567',
        label: 'Walk-in measurement',
        unit: 'cm',
        data: pendingMeasurementData(),
    );
    Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'client_phone' => '+233241234567',
        'client_name' => 'Walk-in',
        'is_internal' => true,
    ]);

    $auth = app(AuthService::class);
    $result = $auth->findOrCreateBySocialProvider(
        provider: 'google',
        providerId: 'google-id-123',
        email: $existingUser->email ?? 'fallback@example.com',
        firstName: 'Test',
        lastName: 'User',
    );

    expect($result['user']->id)->toBe($existingUser->id);
    expect($result['claimed'])->toBe(['orders' => 1, 'measurements' => 1]);
});
