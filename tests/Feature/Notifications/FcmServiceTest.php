<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Notification\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\MessagingError;

uses(RefreshDatabase::class);

it('returns false (without throwing) when messaging is null', function () {
    $service = new FcmService(messaging: null);

    expect($service->send('any-token', 'Title', 'Body'))->toBeFalse();
});

it('returns true when Firebase send succeeds', function () {
    $messaging = Mockery::mock(Messaging::class);
    $messaging->shouldReceive('send')->withAnyArgs()->once()->andReturn(['name' => 'fake']);

    $service = new FcmService(messaging: $messaging);

    expect($service->send('fake-token', 'Hello', 'World', ['k' => 'v']))->toBeTrue();
});

it('clears the user fcm_token when Firebase reports the token is unregistered (BE-PUSH-07)', function () {
    $user = User::create([
        'phone' => '+233241000111',
        'is_verified' => true,
        'fcm_token' => 'stale-device-token',
    ]);

    $messaging = Mockery::mock(Messaging::class);
    $messaging->shouldReceive('send')->once()->andThrow(
        // FcmService matches on message substring `not-registered`; a real
        // Firebase response for an unregistered device contains it.
        new MessagingError('Requested device is not-registered (NOT_FOUND).'),
    );

    $service = new FcmService(messaging: $messaging);
    $result = $service->send('stale-device-token', 'x', 'y');

    expect($result)->toBeFalse();
    expect($user->fresh()->fcm_token)->toBeNull();
});

it('clears the token on the invalid-registration-token error variant', function () {
    $user = User::create([
        'phone' => '+233241000222',
        'is_verified' => true,
        'fcm_token' => 'malformed-token',
    ]);

    $messaging = Mockery::mock(Messaging::class);
    $messaging->shouldReceive('send')->once()->andThrow(
        new MessagingError('The registration token is not a valid FCM registration token (invalid-registration-token).'),
    );

    $service = new FcmService(messaging: $messaging);
    $service->send('malformed-token', 'x', 'y');

    expect($user->fresh()->fcm_token)->toBeNull();
});

it('preserves the token on transient server errors', function () {
    $user = User::create([
        'phone' => '+233241000333',
        'is_verified' => true,
        'fcm_token' => 'still-valid-token',
    ]);

    $messaging = Mockery::mock(Messaging::class);
    $messaging->shouldReceive('send')->once()->andThrow(
        new MessagingError('Internal server error from Firebase (try again later).'),
    );

    $service = new FcmService(messaging: $messaging);
    $service->send('still-valid-token', 'x', 'y');

    // Token is intact - we don't clear on transient failures.
    expect($user->fresh()->fcm_token)->toBe('still-valid-token');
});

it('does not clear other users tokens when one user has a stale token', function () {
    $stale = User::create([
        'phone' => '+233241000444',
        'is_verified' => true,
        'fcm_token' => 'TOKEN_A',
    ]);
    $other = User::create([
        'phone' => '+233241000555',
        'is_verified' => true,
        'fcm_token' => 'TOKEN_B',
    ]);

    $messaging = Mockery::mock(Messaging::class);
    $messaging->shouldReceive('send')->once()->andThrow(
        new MessagingError('Requested device is not-registered.'),
    );

    $service = new FcmService(messaging: $messaging);
    $service->send('TOKEN_A', 'x', 'y');

    expect($stale->fresh()->fcm_token)->toBeNull();
    expect($other->fresh()->fcm_token)->toBe('TOKEN_B');
});

it('catches non-MessagingException Throwables and returns false', function () {
    $messaging = Mockery::mock(Messaging::class);
    $messaging->shouldReceive('send')->once()->andThrow(new \RuntimeException('network bork'));

    $service = new FcmService(messaging: $messaging);

    expect($service->send('any-token', 'x', 'y'))->toBeFalse();
});
