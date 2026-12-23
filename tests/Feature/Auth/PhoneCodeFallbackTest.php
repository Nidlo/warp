<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Services\Messaging\PhoneVerification\VerificationCodeSender;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

const FALLBACK_PHONE = '+233241234567';

beforeEach(function (): void {
    foreach (['otp', 'otp_rate', 'otp_failed', 'otp_lockout'] as $prefix) {
        Redis::del("{$prefix}:phone:".FALLBACK_PHONE);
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

    $this->smsSent = 0;
    $this->smsWorks = true;
    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')->andReturnUsing(function (): bool {
        $this->smsSent++;

        return $this->smsWorks;
    });
    $this->app->instance(SmsService::class, $sms);
});

function fakeProviders(bool $whatsappOk, bool $telegramOk): void
{
    Http::fake([
        'graph.facebook.com/*' => $whatsappOk
            ? Http::response(['messages' => [['id' => 'wamid.1']]])
            : Http::response(['error' => ['code' => 131026]], 400),
        'gatewayapi.telegram.org/*' => $telegramOk
            ? Http::response(['ok' => true, 'result' => ['request_id' => 'r1']])
            : Http::response(['ok' => false, 'error' => 'PHONE_NUMBER_INVALID'], 400),
    ]);
}

it('tries the senders in the configured order', function (): void {
    config(['messaging.verification_drivers' => ['telegram_gateway', 'whatsapp_auth_template', 'sms']]);
    fakeProviders(whatsappOk: true, telegramOk: true);

    expect(app(VerificationCodeSender::class)->send(FALLBACK_PHONE, '123456'))->toBeTrue();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'gatewayapi.telegram.org')
        && $r['phone_number'] === FALLBACK_PHONE
        && $r['code'] === '123456'
        && $r->hasHeader('Authorization', 'Bearer test-gateway-token'));
    expect($this->smsSent)->toBe(0);
});

it('falls through to the next sender when one fails', function (): void {
    fakeProviders(whatsappOk: false, telegramOk: false);

    expect(app(VerificationCodeSender::class)->send(FALLBACK_PHONE, '123456'))->toBeTrue();

    Http::assertSentCount(2);
    expect($this->smsSent)->toBe(1);
});

it('skips a sender that is not configured', function (): void {
    config(['messaging.whatsapp.access_token' => null, 'messaging.telegram.gateway_token' => null]);
    Http::fake();

    expect(app(VerificationCodeSender::class)->send(FALLBACK_PHONE, '123456'))->toBeTrue();

    Http::assertNothingSent();
    expect($this->smsSent)->toBe(1);
});

it('gives a friendly error and leaves no live code when every sender fails', function (): void {
    fakeProviders(whatsappOk: false, telegramOk: false);
    $this->smsWorks = false;

    $result = app(OtpService::class)->requestOtp(FALLBACK_PHONE, app(VerificationCodeSender::class));

    expect($result)->toBe([
        'success' => false,
        'message' => "We couldn't send a code right now. Try again in a few minutes.",
    ]);
    expect(Redis::get('otp:phone:'.FALLBACK_PHONE))->toBeNull();
});

it('never writes the code or the number to the log', function (): void {
    fakeProviders(whatsappOk: false, telegramOk: false);
    $lines = [];
    Log::listen(function ($event) use (&$lines): void {
        $lines[] = $event->message.' '.json_encode($event->context);
    });

    app(VerificationCodeSender::class)->send(FALLBACK_PHONE, '987654');

    expect($lines)->not->toBeEmpty();
    foreach ($lines as $line) {
        expect($line)->not->toContain('987654')->not->toContain('241234567');
    }
});

it('sends the contact-change phone code through the fallback chain', function (): void {
    fakeProviders(whatsappOk: true, telegramOk: true);
    $user = User::factory()->create(['phone' => null]);

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($v: String!) { requestContactChange(channel: PHONE, value: $v) { success message } }',
        'variables' => ['v' => '0241234567'],
    ])->assertJsonPath('data.requestContactChange.success', true);

    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'graph.facebook.com')
        && $r['template']['name'] === 'verification_code'
        && $r['to'] === '233241234567');
    expect($this->smsSent)->toBe(0);
});
