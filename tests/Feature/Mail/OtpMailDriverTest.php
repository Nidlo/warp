<?php

declare(strict_types=1);

use App\Models\OutboundMessage;
use App\Services\Auth\EmailOtpSender;
use App\Services\Auth\OtpService;
use App\Services\Mail\BrevoMailer;
use App\Services\Messaging\OutboundMessageLogger;
use App\Services\Notification\ResendMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Redis::del('otp:email:ama@example.com', 'otp_rate:email:ama@example.com');
    config(['mail.otp_driver' => 'brevo', 'services.brevo.key' => 'brevo-test-key']);
});

it('sends the sign-in code through brevo when it is the otp driver', function () {
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => '<abc@smtp-relay.brevo.com>'], 201)]);
    $resend = Mockery::mock(ResendMailer::class);
    $resend->shouldNotReceive('send');
    app()->instance(ResendMailer::class, $resend);

    expect(app(EmailOtpSender::class)->send('ama@example.com', '123456'))->toBeTrue();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.brevo.com/v3/smtp/email'
        && $request->hasHeader('api-key', 'brevo-test-key')
        && $request['to'] === [['email' => 'ama@example.com']]
        && str_contains((string) $request['htmlContent'], '123456'));
});

it('uses resend when it is the otp driver', function () {
    config(['mail.otp_driver' => 'resend']);
    Http::fake();
    $resend = Mockery::mock(ResendMailer::class);
    $resend->shouldReceive('send')->once()->andReturn('re_123');
    app()->instance(ResendMailer::class, $resend);

    expect(app(EmailOtpSender::class)->send('ama@example.com', '123456'))->toBeTrue();

    Http::assertNothingSent();
});

it('withholds the code from the log and the recipient from the app log', function () {
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => 'm-1'], 201)]);

    app(EmailOtpSender::class)->send('ama@example.com', '654321');

    $row = OutboundMessage::query()->sole();
    expect($row->body)->toBe(OutboundMessageLogger::REDACTED_BODY)
        ->and($row->provider)->toBe('brevo')
        ->and($row->provider_message_id)->toBe('m-1');
});

it('reports a brevo failure without the address and clears the stored code', function () {
    Http::fake(['api.brevo.com/*' => Http::response(['message' => 'unauthorized'], 401)]);
    Log::spy();

    $result = app(OtpService::class)->requestEmailOtp('ama@example.com');

    expect($result['success'])->toBeFalse()
        ->and($result['message'])->toBe("We couldn't send the code. Try again.")
        ->and(Redis::get('otp:email:ama@example.com'))->toBeNull();

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context): bool => $message === 'BrevoMailer send failed'
            && ! str_contains(json_encode($context), 'ama@example.com'),
    );
});

it('skips the send and treats it as delivered when no brevo key is set', function () {
    config(['services.brevo.key' => null]);
    Http::fake();

    expect(app(BrevoMailer::class)->isConfigured())->toBeFalse()
        ->and(app(EmailOtpSender::class)->send('ama@example.com', '123456'))->toBeTrue();

    Http::assertNothingSent();
});

it('logs the sign-in code when running locally', function () {
    config(['mail.otp_driver' => 'resend', 'services.resend.key' => null]);
    app()['env'] = 'local';
    Log::spy();

    try {
        app(EmailOtpSender::class)->send('ama@example.com', '123456');
    } finally {
        app()['env'] = 'testing';
    }

    Log::shouldHaveReceived('info')
        ->with('Local sign-in code for ama@example.com: 123456')
        ->once();
});

it('never logs the sign-in code outside local', function () {
    Http::fake(['api.brevo.com/*' => Http::response(['messageId' => 'm-2'], 201)]);
    app()['env'] = 'production';
    Log::spy();

    try {
        app(EmailOtpSender::class)->send('ama@example.com', '123456');
    } finally {
        app()['env'] = 'testing';
    }

    Log::shouldNotHaveReceived('info', ['Local sign-in code for ama@example.com: 123456']);
});
