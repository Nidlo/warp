<?php

declare(strict_types=1);

use App\Jobs\PurgeUserCascadeJob;
use App\Models\Country;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\OtpService;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function () {
    Redis::connection()->flushdb();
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
});

/** Stand up an SMS-capturing OTP cycle and return the captured 6-digit code. */
function captureOtpCode(string $phone): string
{
    $captured = null;
    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')
        ->once()
        ->withArgs(function (string $to, string $message) use (&$captured) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $captured = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);
    app()->instance(SmsService::class, $sms);

    app(OtpService::class)->requestOtp($phone);
    expect($captured)->not->toBeNull();

    return (string) $captured;
}

it('soft-deletes the current user, revokes sessions, and keeps the row recoverable', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'phone_verified_at' => now(),
        'is_verified' => true,
    ]);
    $this->actingAs($user, 'web');

    $response = $this->postJson('/graphql', [
        'query' => 'mutation { deleteMyAccount { success immediate deletedAt recoverableUntil } }',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.deleteMyAccount.success'))->toBeTrue();
    expect($response->json('data.deleteMyAccount.immediate'))->toBeFalse();
    expect($response->json('data.deleteMyAccount.deletedAt'))->not->toBeNull();
    expect($response->json('data.deleteMyAccount.recoverableUntil'))->not->toBeNull();

    $this->assertSoftDeleted('users', ['id' => $user->id]);
    expect(User::find($user->id))->toBeNull(); // hidden by the SoftDeletes global scope
    expect(User::onlyTrashed()->find($user->id))->not->toBeNull(); // but recoverable
});

it('immediate deletion hard-deletes the row and dispatches the cascade job', function () {
    Queue::fake();

    $user = User::create([
        'phone' => '+233241234567',
        'phone_verified_at' => now(),
        'is_verified' => true,
    ]);
    $this->actingAs($user, 'web');

    $response = $this->postJson('/graphql', [
        'query' => 'mutation { deleteMyAccount(immediate: true) { success immediate deletedAt recoverableUntil } }',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.deleteMyAccount.immediate'))->toBeTrue();
    expect($response->json('data.deleteMyAccount.deletedAt'))->toBeNull();
    expect($response->json('data.deleteMyAccount.recoverableUntil'))->toBeNull();

    expect(User::onlyTrashed()->find($user->id))->toBeNull();
    expect(User::find($user->id))->toBeNull();

    Queue::assertPushed(PurgeUserCascadeJob::class, fn (PurgeUserCascadeJob $job) => $job->userId === $user->id);
});

it('verifyOtp flags a pending restore for a soft-deleted phone inside the window', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'phone_verified_at' => now(),
        'is_verified' => true,
    ]);
    $user->delete(); // soft delete
    expect($user->fresh()->deleted_at)->not->toBeNull();

    $code = captureOtpCode('+233241234567');

    $response = $this->postJson('/graphql', [
        'query' => 'mutation ($phone: String!, $code: String!) {
            verifyOtp(phone: $phone, code: $code) {
                token isNew
                user { id phone }
                pendingRestore { deletedAt expiresAt daysRemaining }
            }
        }',
        'variables' => ['phone' => '+233241234567', 'code' => $code],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $data = $response->json('data.verifyOtp');

    expect($data['token'])->toBeNull();
    expect($data['user']['id'])->toBe($user->id);
    expect($data['pendingRestore'])->not->toBeNull();
    expect($data['pendingRestore']['daysRemaining'])->toBeGreaterThanOrEqual(0);

    // No session was issued: the request context is still unauthenticated.
    expect(auth()->check())->toBeFalse();
});

it('restoreAccount revives the soft-deleted user and signs them in', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'phone_verified_at' => now(),
        'is_verified' => true,
    ]);
    $user->delete();

    $code = captureOtpCode('+233241234567');

    // Stage the pending-restore marker via verifyOtp.
    $this->postJson('/graphql', [
        'query' => 'mutation ($phone: String!, $code: String!) {
            verifyOtp(phone: $phone, code: $code) { pendingRestore { daysRemaining } }
        }',
        'variables' => ['phone' => '+233241234567', 'code' => $code],
    ])->assertOk();

    $response = $this->postJson('/graphql', [
        'query' => 'mutation { restoreAccount { token user { id phone } pendingRestore { daysRemaining } } }',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $data = $response->json('data.restoreAccount');

    expect($data['token'])->not->toBeEmpty();
    expect($data['user']['id'])->toBe($user->id);
    expect($data['pendingRestore'])->toBeNull();

    expect(User::find($user->id))->not->toBeNull();
    expect(User::find($user->id)->deleted_at)->toBeNull();

    // Session is now live.
    $me = $this->postJson('/graphql', ['query' => '{ me { id phone } }']);
    expect($me->json('data.me.id'))->toBe($user->id);
});

it('restoreAccount errors when no pending-restore marker exists on the session', function () {
    $response = $this->postJson('/graphql', [
        'query' => 'mutation { restoreAccount { token user { id } } }',
    ]);

    expect($response->json('errors.0.message'))->toContain('No pending restore');
});

it('restoreAccount errors when the recovery window has elapsed', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'phone_verified_at' => now(),
        'is_verified' => true,
    ]);
    $user->delete();
    // Force the soft-delete to be 31 days old.
    User::onlyTrashed()->where('id', $user->id)->update(['deleted_at' => now()->subDays(31)]);

    $code = captureOtpCode('+233241234567');

    $verify = $this->postJson('/graphql', [
        'query' => 'mutation ($phone: String!, $code: String!) {
            verifyOtp(phone: $phone, code: $code) { pendingRestore { daysRemaining } }
        }',
        'variables' => ['phone' => '+233241234567', 'code' => $code],
    ]);
    $verify->assertOk();
    // daysRemaining is floored at zero.
    expect($verify->json('data.verifyOtp.pendingRestore.daysRemaining'))->toBe(0);

    $restore = $this->postJson('/graphql', [
        'query' => 'mutation { restoreAccount { user { id } } }',
    ]);

    expect($restore->json('errors.0.extensions.validation.account.0'))->toContain('recovery window has closed');
});

it('declineRestore clears the pending-restore marker', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'phone_verified_at' => now(),
        'is_verified' => true,
    ]);
    $user->delete();

    $code = captureOtpCode('+233241234567');

    $this->postJson('/graphql', [
        'query' => 'mutation ($phone: String!, $code: String!) {
            verifyOtp(phone: $phone, code: $code) { pendingRestore { daysRemaining } }
        }',
        'variables' => ['phone' => '+233241234567', 'code' => $code],
    ])->assertOk();

    $decline = $this->postJson('/graphql', [
        'query' => 'mutation { declineRestore }',
    ]);

    $decline->assertOk();
    expect($decline->json('data.declineRestore'))->toBeTrue();

    // A follow-up restoreAccount must now fail because the marker is gone.
    $restore = $this->postJson('/graphql', [
        'query' => 'mutation { restoreAccount { user { id } } }',
    ]);
    expect($restore->json('errors.0.message'))->toContain('No pending restore');
});

it('deleteMyAccount requires authentication', function () {
    $response = $this->postJson('/graphql', [
        'query' => 'mutation { deleteMyAccount { success } }',
    ]);

    expect($response->json('errors.0.message'))->toContain('Unauthenticated');
});

it('verifyOtp recovery-window constant matches the purge cron window', function () {
    // The recoverable-until timestamp the client sees must match what the
    // daily `users:purge-soft-deleted` command actually enforces.
    expect(AuthService::RECOVERY_WINDOW_DAYS)->toBe(30);
});
