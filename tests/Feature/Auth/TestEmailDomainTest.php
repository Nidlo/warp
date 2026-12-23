<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\EmailOtpSender;
use App\Services\Auth\OtpService;
use App\Services\Auth\SocialAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['auth.otp.test_email_domain' => 'test.nidlo.local', 'auth.otp.test_code' => '424242']);
    foreach (['otp', 'otp_rate', 'otp_failed', 'otp_lockout'] as $prefix) {
        Redis::del("{$prefix}:email:client@test.nidlo.local", "{$prefix}:email:ama@example.com");
    }
    $this->sender = Mockery::mock(EmailOtpSender::class);
    app()->instance(EmailOtpSender::class, $this->sender);
});

it('accepts the fixed code for the test domain without sending mail', function () {
    $this->sender->shouldNotReceive('send');
    $service = app(OtpService::class);

    expect($service->requestEmailOtp('Client@Test.Nidlo.Local')['success'])->toBeTrue()
        ->and($service->verifyEmailOtp('client@test.nidlo.local', '424242')['success'])->toBeTrue()
        ->and($service->verifyEmailOtp('client@test.nidlo.local', '424242')['success'])->toBeFalse();
});

it('signs in through the mutation with the fixed code', function () {
    $this->sender->shouldNotReceive('send');

    $this->postJson('/graphql', [
        'query' => 'mutation ($e: String!) { requestEmailOtp(email: $e) { success } }',
        'variables' => ['e' => 'client@test.nidlo.local'],
    ])->assertJsonPath('data.requestEmailOtp.success', true);

    $this->postJson('/graphql', [
        'query' => 'mutation ($e: String!, $c: String!) { verifyEmailOtp(email: $e, code: $c) { user { id } } }',
        'variables' => ['e' => 'client@test.nidlo.local', 'c' => '424242'],
    ])->assertJsonMissingPath('errors');

    expect(User::query()->where('email', 'client@test.nidlo.local')->exists())->toBeTrue();
});

it('sends a real code to other domains', function () {
    $this->sender->shouldReceive('send')->once()->andReturnTrue();

    app(OtpService::class)->requestEmailOtp('ama@example.com');

    expect(Redis::get('otp:email:ama@example.com'))->not->toBe(hash('sha256', '424242'));
});

it('turns both test shortcuts off outside the testing environment', function () {
    app()->detectEnvironment(fn () => 'production');
    $this->sender->shouldReceive('send')->once()->andReturnTrue();

    app(OtpService::class)->requestEmailOtp('client@test.nidlo.local');

    expect(Redis::get('otp:email:client@test.nidlo.local'))->not->toBe(hash('sha256', '424242'));

    config(['services.google.client_id' => 'cid']);
    Http::fake(['oauth2.googleapis.com/*' => Http::response([], 400)]);
    expect(fn () => app(SocialAuthService::class)->verify('google', 'test:client@test.nidlo.local'))
        ->toThrow(GraphQL\Error\Error::class);
});

it('turns the shortcut off when no test domain is set', function () {
    config(['auth.otp.test_email_domain' => null]);
    $this->sender->shouldReceive('send')->once()->andReturnTrue();

    app(OtpService::class)->requestEmailOtp('client@test.nidlo.local');

    expect(Redis::get('otp:email:client@test.nidlo.local'))->not->toBe(hash('sha256', '424242'));
});

it('signs in with a test google token on the test domain only', function () {
    $identity = app(SocialAuthService::class)->verify('google', 'test:Client@Test.Nidlo.Local');

    expect($identity['email'])->toBe('client@test.nidlo.local')
        ->and($identity['id'])->toStartWith('test-');

    config(['services.google.client_id' => 'cid']);
    Http::fake(['oauth2.googleapis.com/*' => Http::response([], 400)]);
    expect(fn () => app(SocialAuthService::class)->verify('google', 'test:ama@example.com'))
        ->toThrow(GraphQL\Error\Error::class);
});
