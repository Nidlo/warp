<?php

declare(strict_types=1);

use App\Models\Order;
use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function () {
    Redis::connection()->flushdb();
    RateLimiter::clear('otp:email:ama@example.com');
    Cache::flush();
});

// --- requestEmailOtp ---

it('sends a code to a valid email and stores a hashed OTP in Redis', function () {
    // No RESEND_API_KEY in tests, so ResendMailer no-ops with `null`
    // and EmailOtpSender treats "not configured" as delivered (the
    // Redis entry is what the verify path reads anyway).
    $response = $this->postJson('/graphql', [
        'query' => 'mutation ($email: String!) { requestEmailOtp(email: $email) { success message } }',
        'variables' => ['email' => 'ama@example.com'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.requestEmailOtp.success'))->toBeTrue();
    expect(Redis::get('otp:email:ama@example.com'))->not->toBeNull();
});

it('rejects an invalid email format with a friendly error', function () {
    $response = $this->postJson('/graphql', [
        'query' => 'mutation ($email: String!) { requestEmailOtp(email: $email) { success message } }',
        'variables' => ['email' => 'not-an-email'],
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('valid email');
});

it('normalizes email casing so the OTP key is canonical', function () {
    // Whatever case the caller used, the Redis key uses the lowercased
    // form so a follow-up verify with a different case still matches.
    $this->postJson('/graphql', [
        'query' => 'mutation ($email: String!) { requestEmailOtp(email: $email) { success } }',
        'variables' => ['email' => 'Ama@Example.com'],
    ]);

    expect(Redis::get('otp:email:ama@example.com'))->not->toBeNull();
});

it('rate-limits a single email to 3 requests per hour with a friendly message', function () {
    $payload = [
        'query' => 'mutation ($email: String!) { requestEmailOtp(email: $email) { success } }',
        'variables' => ['email' => 'rate@example.com'],
    ];
    for ($i = 0; $i < 3; $i++) {
        $this->postJson('/graphql', $payload)->assertOk();
    }
    $fourth = $this->postJson('/graphql', $payload);

    expect($fourth->json('errors.0.message'))
        ->toContain('Too many code requests for this email');
});

// --- verifyEmailOtp ---

it('signs in (creates new user) when the code matches and the email is fresh', function () {
    $email = 'newuser@example.com';
    // Drive a code through the normal request path so the Redis entry
    // exists; then pull the raw code out by re-hashing - tests never
    // see the cleartext code in real production code either, but we
    // can read what we PUT by inverse-hashing: easier to just request
    // a known code by fixing the random seed isn't worth it. Instead
    // we exercise the boundary by storing a known hash directly.
    Redis::setex('otp:email:'.$email, 300, hash('sha256', '123456'));

    $response = $this->postJson('/graphql', [
        'query' => '
            mutation ($email: String!, $code: String!) {
                verifyEmailOtp(email: $email, code: $code) {
                    isNew
                    user { id email }
                }
            }
        ',
        'variables' => ['email' => $email, 'code' => '123456'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.verifyEmailOtp.isNew'))->toBeTrue();
    expect($response->json('data.verifyEmailOtp.user.email'))->toBe($email);
});

it('matches an existing user case-insensitively (sign-in, not signup)', function () {
    $existing = User::factory()->create(['email' => 'ama.owusu@example.com']);
    Redis::setex('otp:email:ama.owusu@example.com', 300, hash('sha256', '987654'));

    $response = $this->postJson('/graphql', [
        'query' => 'mutation ($email: String!, $code: String!) { verifyEmailOtp(email: $email, code: $code) { isNew user { id } } }',
        'variables' => ['email' => 'Ama.Owusu@Example.com', 'code' => '987654'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.verifyEmailOtp.isNew'))->toBeFalse();
    expect($response->json('data.verifyEmailOtp.user.id'))->toBe($existing->id);
});

it('claims orders the designer parked against the email on first signup', function () {
    // Tie-in with the order-link work: a designer parked an order
    // against this email; when the user signs up via email OTP, the
    // orphan should claim. The path runs via linkOrphansByPhone which
    // now also invokes linkOrdersByEmail.
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => null,
        'client_email' => 'claim@example.com',
        'status' => \App\Enums\OrderStatus::Pending,
    ]);

    Redis::setex('otp:email:claim@example.com', 300, hash('sha256', '424242'));

    $response = $this->postJson('/graphql', [
        'query' => 'mutation ($email: String!, $code: String!) { verifyEmailOtp(email: $email, code: $code) { claimedOrdersCount user { id } } }',
        'variables' => ['email' => 'claim@example.com', 'code' => '424242'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.verifyEmailOtp.claimedOrdersCount'))->toBe(1);
    expect($order->fresh()->client_id)
        ->toBe($response->json('data.verifyEmailOtp.user.id'));
});

it('rejects a wrong code with a friendly remaining-attempts message', function () {
    Redis::setex('otp:email:wrong@example.com', 300, hash('sha256', '111111'));

    $response = $this->postJson('/graphql', [
        'query' => 'mutation ($email: String!, $code: String!) { verifyEmailOtp(email: $email, code: $code) { user { id } } }',
        'variables' => ['email' => 'wrong@example.com', 'code' => '222222'],
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('Invalid code');
});

it('rejects an expired code with the prompt to request a new one', function () {
    $response = $this->postJson('/graphql', [
        'query' => 'mutation ($email: String!, $code: String!) { verifyEmailOtp(email: $email, code: $code) { user { id } } }',
        'variables' => ['email' => 'noentry@example.com', 'code' => '111111'],
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('expired');
});

it('keeps an email code for ten minutes', function () {
    $this->postJson('/graphql', [
        'query' => 'mutation ($email: String!) { requestEmailOtp(email: $email) { success } }',
        'variables' => ['email' => 'ttl@example.com'],
    ]);

    expect(Redis::ttl('otp:email:ttl@example.com'))->toBeGreaterThan(590)->toBeLessThanOrEqual(600);
});

it('allows four wrong email codes and still accepts the right one', function () {
    Redis::setex('otp:email:four@example.com', 600, hash('sha256', '000000'));
    $service = app(\App\Services\Auth\OtpService::class);

    for ($i = 0; $i < 4; $i++) {
        expect($service->verifyEmailOtp('four@example.com', '999999')['message'])->toContain('Invalid code');
    }

    expect($service->verifyEmailOtp('four@example.com', '000000')['success'])->toBeTrue();
});

it('locks the email for 15 minutes on the 5th wrong code, even against the right code', function () {
    // We exercise the lockout via the service directly so we don't
    // burn the per-IP / per-email throttle bucket the resolver-layer
    // limiter would otherwise hit first.
    Redis::setex('otp:email:locked@example.com', 600, hash('sha256', '000000'));
    $service = app(\App\Services\Auth\OtpService::class);

    for ($i = 0; $i < 4; $i++) {
        $service->verifyEmailOtp('locked@example.com', '999999');
    }
    $fifth = $service->verifyEmailOtp('locked@example.com', '999999');

    expect($fifth['success'])->toBeFalse()
        ->and($fifth['message'])->toBe('Too many failed attempts. Try again in 15 minutes.')
        ->and(Redis::ttl('otp_lockout:email:locked@example.com'))->toBeGreaterThan(890);

    Redis::setex('otp:email:locked@example.com', 600, hash('sha256', '000000'));
    $right = $service->verifyEmailOtp('locked@example.com', '000000');

    expect($right['success'])->toBeFalse()
        ->and($right['message'])->toContain('locked');
});

it('lifts the email lockout once it expires', function () {
    Redis::setex('otp:email:lifted@example.com', 600, hash('sha256', '000000'));
    $service = app(\App\Services\Auth\OtpService::class);

    for ($i = 0; $i < 5; $i++) {
        $service->verifyEmailOtp('lifted@example.com', '999999');
    }
    Redis::del('otp_lockout:email:lifted@example.com');
    Redis::setex('otp:email:lifted@example.com', 600, hash('sha256', '000000'));

    expect($service->verifyEmailOtp('lifted@example.com', '000000')['success'])->toBeTrue();
});

it('accepts an email code only once', function () {
    Redis::setex('otp:email:once@example.com', 600, hash('sha256', '000000'));
    $service = app(\App\Services\Auth\OtpService::class);

    expect($service->verifyEmailOtp('once@example.com', '000000')['success'])->toBeTrue()
        ->and($service->verifyEmailOtp('once@example.com', '000000')['message'])->toContain('expired');
});

it('keeps the phone lockout at three wrong codes', function () {
    Redis::setex('otp:phone:+233241234567', 300, hash('sha256', '000000'));
    $service = app(\App\Services\Auth\OtpService::class);

    $service->verifyOtp('+233241234567', '999999');
    $service->verifyOtp('+233241234567', '999999');

    expect($service->verifyOtp('+233241234567', '999999')['message'])->toContain('Too many failed attempts');
});

// --- AuthService::findOrCreateByEmail (direct service-level coverage) ---

it('findOrCreateByEmail returns an existing user without creating a new one', function () {
    $existing = User::factory()->create(['email' => 'reuse@example.com']);
    $result = app(AuthService::class)->findOrCreateByEmail('REUSE@example.com');

    expect($result['is_new'])->toBeFalse();
    expect($result['user']->id)->toBe($existing->id);
    expect(User::query()->where('email', 'reuse@example.com')->count())->toBe(1);
});

it('findOrCreateByEmail flags pending_restore for a soft-deleted account', function () {
    $user = User::factory()->create(['email' => 'gone@example.com']);
    $user->delete();

    $result = app(AuthService::class)->findOrCreateByEmail('gone@example.com');

    expect($result['pending_restore'])->toBeTrue();
    expect($result['user']->id)->toBe($user->id);
});

it('wipes the stored OTP code from Redis when the email send fails', function () {
    // Closes the user-reported race: a "failed" toast on the
    // frontend used to leave a valid code in Redis. Any delayed
    // delivery (Resend retry, queue catch-up, etc.) would then be
    // accepted by verifyEmailOtp, contradicting the failure message.
    // After this guard, a failed send means no live code AND a
    // refunded rate-limit tick.
    $sender = Mockery::mock(\App\Services\Auth\EmailOtpSender::class);
    $sender->shouldReceive('send')->once()->andReturn(false);
    $service = new \App\Services\Auth\OtpService(
        Mockery::mock(\App\Services\Sms\SmsService::class),
        $sender,
    );

    $result = $service->requestEmailOtp('rollback@example.com');

    expect($result['success'])->toBeFalse();
    expect(Redis::get('otp:email:rollback@example.com'))->toBeNull();
    // Rate-limit window should have been refunded too: the next call
    // is allowed to fire without bumping into the per-email cap.
    expect(Redis::get('otp_rate:email:rollback@example.com'))->toBeNull();
});
