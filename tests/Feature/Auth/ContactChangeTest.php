<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\EmailOtpSender;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

/**
 * A phone or email joins an account only after the user proves they own it
 * with a code sent to it. Until then nothing changes, and nothing parked
 * against that contact can be claimed.
 */
beforeEach(function (): void {
    // Clear only this file's OTP state, never the whole Redis database.
    foreach (['phone:+233241234567', 'email:ama@example.com'] as $handle) {
        foreach (['otp', 'otp_rate', 'otp_failed', 'otp_lockout'] as $prefix) {
            Redis::del("{$prefix}:{$handle}");
        }
    }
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

    config(['messaging.verification_drivers' => ['sms']]);
    $this->sentCode = null;
    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')->andReturnUsing(function (string $phone, string $message): bool {
        preg_match('/code is: (\d{6})/', $message, $m);
        $this->sentTo = $phone;
        $this->sentCode = $m[1] ?? null;

        return true;
    });
    $this->app->instance(SmsService::class, $sms);

    $email = Mockery::mock(EmailOtpSender::class);
    $email->shouldReceive('send')->andReturnUsing(function (string $to, string $code): bool {
        $this->sentTo = $to;
        $this->sentCode = $code;

        return true;
    });
    $this->app->instance(EmailOtpSender::class, $email);
});

function requestChange(string $channel, string $value): array
{
    return [
        'query' => 'mutation ($c: ContactChannel!, $v: String!) { requestContactChange(channel: $c, value: $v) { success message } }',
        'variables' => ['c' => $channel, 'v' => $value],
    ];
}

function confirmChange(string $channel, string $value, string $code): array
{
    return [
        'query' => 'mutation ($c: ContactChannel!, $v: String!, $k: String!) {
            confirmContactChange(channel: $c, value: $v, code: $k) { id phone email phoneVerifiedAt emailVerifiedAt }
        }',
        'variables' => ['c' => $channel, 'v' => $value, 'k' => $code],
    ];
}

it('changes the phone only after the code sent to the new number is confirmed', function (): void {
    $user = User::factory()->create(['phone' => '+233201111111', 'phone_verified_at' => now()]);

    $this->actingAs($user, 'sanctum')->postJson('/graphql', requestChange('PHONE', '0241234567'))
        ->assertJsonPath('data.requestContactChange.success', true);

    expect($this->sentTo)->toBe('+233241234567')
        ->and($user->fresh()->phone)->toBe('+233201111111');

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', confirmChange('PHONE', '0241234567', $this->sentCode));

    $response->assertJsonMissingPath('errors');
    expect($user->fresh()->phone)->toBe('+233241234567')
        ->and($user->fresh()->phone_verified_at)->not->toBeNull();
});

it('keeps the old phone when the code is wrong', function (): void {
    $user = User::factory()->create(['phone' => '+233201111111', 'phone_verified_at' => now()]);
    $this->actingAs($user, 'sanctum')->postJson('/graphql', requestChange('PHONE', '0241234567'));

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', confirmChange('PHONE', '0241234567', '000000'));

    expect($response->json('errors.0.extensions.validation.code'))->not->toBeNull()
        ->and($user->fresh()->phone)->toBe('+233201111111');
});

it('refuses a phone that belongs to another account without sending a code', function (): void {
    User::factory()->create(['phone' => '+233241234567']);
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', requestChange('PHONE', '0241234567'));

    expect($response->json('errors.0.extensions.validation.value'))->not->toBeNull()
        ->and($this->sentCode)->toBeNull();
});

it('claims orders parked against the phone once it is verified', function (): void {
    $user = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => null,
        'client_phone' => '+233241234567',
        'is_internal' => true,
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/graphql', requestChange('PHONE', '0241234567'));
    $this->actingAs($user, 'sanctum')->postJson('/graphql', confirmChange('PHONE', '0241234567', $this->sentCode))
        ->assertJsonMissingPath('errors');

    expect($order->fresh()->client_id)->toBe($user->id);
});

it('never lets an unverified phone claim parked orders', function (): void {
    // The old hole: a phone typed into the profile without verification.
    $attacker = User::factory()->create(['phone' => '+233241234567', 'phone_verified_at' => null]);
    $order = Order::factory()->create([
        'client_id' => null,
        'client_phone' => '+233241234567',
        'is_internal' => true,
    ]);

    app(AuthService::class)->linkOrphansByPhone($attacker);

    expect($order->fresh()->client_id)->toBeNull();
});

it('verifies a new email and releases an unverified claim on it', function (): void {
    $squatter = User::factory()->create(['email' => 'ama@example.com', 'email_verified_at' => null]);
    $user = User::factory()->create(['email' => null]);

    $this->actingAs($user, 'sanctum')->postJson('/graphql', requestChange('EMAIL', 'Ama@Example.com'))
        ->assertJsonPath('data.requestContactChange.success', true);
    expect($this->sentTo)->toBe('ama@example.com');

    $this->actingAs($user, 'sanctum')->postJson('/graphql', confirmChange('EMAIL', 'ama@example.com', $this->sentCode))
        ->assertJsonMissingPath('errors');

    expect($user->fresh()->email)->toBe('ama@example.com')
        ->and($user->fresh()->email_verified_at)->not->toBeNull()
        ->and($squatter->fresh()->email)->toBeNull();
});

it('ignores an email sent through updateMyInfo', function (): void {
    $user = User::factory()->create(['email' => null]);

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($input: UpdateMyInfoInput!) { updateMyInfo(input: $input) { id email } }',
        'variables' => ['input' => ['email' => 'victim@example.com', 'firstName' => 'Kofi']],
    ])->assertJsonMissingPath('errors');

    expect($user->fresh()->email)->toBeNull()
        ->and($user->fresh()->first_name)->toBe('Kofi');
});
