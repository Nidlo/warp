<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function () {
    Redis::connection()->flushdb();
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
    expect($response->json('errors.0.message'))->toContain('valid Ghana phone number');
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

it('allows authenticated user to select a role', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                selectRole(role: CLIENT) {
                    id
                    role
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($user->refresh()->role)->toBe(UserRole::Client);
});

it('creates profile when designer role is selected', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                selectRole(role: DESIGNER) {
                    id
                    role
                    profile {
                        id
                        isAcceptingOrders
                    }
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($user->refresh()->role)->toBe(UserRole::Designer);
    $this->assertDatabaseHas('profiles', ['user_id' => $user->id]);
});

it('prevents changing role once set', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
        'role' => UserRole::Client,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                selectRole(role: DESIGNER) {
                    id
                    role
                }
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('already been selected');
});

it('rejects organization role as coming soon', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation {
                selectRole(role: ORGANIZATION) {
                    id
                }
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('coming soon');
});

it('returns current user via me query', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'name' => 'Kofi Mensah',
        'role' => UserRole::Client,
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            query {
                me {
                    id
                    name
                    phone
                    isVerified
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.me.name'))->toBe('Kofi Mensah');
    expect($response->json('data.me.phone'))->toBe('+233241234567');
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
