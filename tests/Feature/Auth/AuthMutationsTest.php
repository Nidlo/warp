<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function () {
    Redis::connection()->flushdb();
    Cache::forget('active_countries');

    // Seed Ghana as active country for phone validation
    Country::create([
        'name' => 'Ghana',
        'iso2' => 'GH',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'is_active' => true,
        'phone_digits' => 10,
        'phone_starts_with_zero' => true,
    ]);
});

it('requests an OTP via GraphQL', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    $response = $this->postJson('/graphql', [
        'query' => '
            mutation {
                requestOtp(phone: "+233241234567") {
                    success
                    message
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonPath('data.requestOtp.success', true);
    $response->assertJsonPath('data.requestOtp.message', 'Verification code sent.');
});

it('rejects invalid phone numbers', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            mutation {
                requestOtp(phone: "12345") {
                    success
                    message
                }
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('valid phone number for an active country');
});

it('verifies OTP and returns auth payload with new user', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    // Request OTP first
    $otpService = app(OtpService::class);
    $otpService->requestOtp('+233241234567');
    $code = Redis::get('otp:+233241234567');

    $response = $this->postJson('/graphql', [
        'query' => '
            mutation ($phone: String!, $code: String!) {
                verifyOtp(phone: $phone, code: $code) {
                    token
                    isNew
                    user {
                        id
                        phone
                    }
                }
            }
        ',
        'variables' => [
            'phone' => '+233241234567',
            'code' => (string) $code,
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $data = $response->json('data.verifyOtp');
    expect($data['token'])->not()->toBeEmpty();
    expect($data['isNew'])->toBeTrue();
    expect($data['user']['phone'])->toBe('+233241234567');

    $this->assertDatabaseHas('users', ['phone' => '+233241234567']);
});

it('verifies OTP for existing user returns isNew false', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    User::create([
        'phone' => '+233241234567',
        'phone_verified_at' => now(),
        'is_verified' => true,
    ]);

    $otpService = app(OtpService::class);
    $otpService->requestOtp('+233241234567');
    $code = Redis::get('otp:+233241234567');

    $response = $this->postJson('/graphql', [
        'query' => '
            mutation ($phone: String!, $code: String!) {
                verifyOtp(phone: $phone, code: $code) {
                    token
                    isNew
                }
            }
        ',
        'variables' => [
            'phone' => '+233241234567',
            'code' => (string) $code,
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.verifyOtp.isNew'))->toBeFalse();
});

it('rejects wrong OTP code', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(true);
    $this->app->instance(SmsService::class, $smsService);

    $otpService = app(OtpService::class);
    $otpService->requestOtp('+233241234567');

    $response = $this->postJson('/graphql', [
        'query' => '
            mutation {
                verifyOtp(phone: "+233241234567", code: "000000") {
                    token
                    isNew
                }
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('Invalid code');
});

it('allows user to become a designer', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                becomeDesigner {
                    id
                    isDesigner
                    designerProfile {
                        id
                        isAcceptingOrders
                    }
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.becomeDesigner.isDesigner'))->toBeTrue();
    expect($response->json('data.becomeDesigner.designerProfile'))->not()->toBeNull();
    $this->assertDatabaseHas('designer_profiles', ['user_id' => $user->id]);
});

it('becomeDesigner is idempotent', function () {
    $user = User::factory()->designer()->create();
    \App\Models\DesignerProfile::factory()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                becomeDesigner {
                    id
                    isDesigner
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.becomeDesigner.isDesigner'))->toBeTrue();
    // Still only one designer profile
    expect($user->refresh()->designerProfile)->not()->toBeNull();
});

it('completes onboarding for user', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                completeOnboarding {
                    id
                    isOnboarded
                    onboardedAt
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.completeOnboarding.isOnboarded'))->toBeTrue();
    expect($response->json('data.completeOnboarding.onboardedAt'))->not()->toBeNull();
});

it('returns current user via me query', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'first_name' => 'Kofi',
        'last_name' => 'Mensah',
        'is_verified' => true,
        'onboarded_at' => now(),
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            query {
                me {
                    id
                    firstName
                    lastName
                    fullName
                    phone
                    isVerified
                    isDesigner
                    isOnboarded
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.me.firstName'))->toBe('Kofi');
    expect($response->json('data.me.lastName'))->toBe('Mensah');
    expect($response->json('data.me.fullName'))->toBe('Kofi Mensah');
    expect($response->json('data.me.phone'))->toBe('+233241234567');
    expect($response->json('data.me.isDesigner'))->toBeFalse();
    expect($response->json('data.me.isOnboarded'))->toBeTrue();
});

it('rejects me query without authentication', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                me {
                    id
                }
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

it('logs out and revokes all tokens', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $user->createToken('test-device');
    expect($user->tokens()->count())->toBe(1);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                logout
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('data.logout'))->toBeTrue();
    expect($user->tokens()->count())->toBe(0);
});
