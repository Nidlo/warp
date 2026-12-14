<?php

declare(strict_types=1);

it('parses the fallback order into channel keys', function () {
    expect(config('messaging.fallback_order'))->toBe(['push', 'telegram', 'whatsapp', 'email', 'sms']);
    expect(config('messaging.verification_drivers'))->toBe(['whatsapp_auth_template', 'telegram_gateway', 'sms']);
});

it('keeps later messaging features off by default', function () {
    expect(config('messaging.features'))->each->toBeFalse();
});

it('gives email codes ten minutes and five tries with phone sign-in off', function () {
    expect(config('auth.otp.ttl'))->toBe(600)
        ->and(config('auth.otp.max_attempts'))->toBe(5)
        ->and(config('auth.otp.lockout_seconds'))->toBe(900)
        ->and(config('auth.otp.legacy_phone_login'))->toBeFalse();
});

it('lists every whatsapp template with a language and a known cost category', function () {
    foreach (config('messaging.whatsapp.templates') as $template) {
        expect($template['language'])->toBeString()->not->toBeEmpty()
            ->and(config('messaging.whatsapp.costs'))->toHaveKey($template['category']);
    }
});
