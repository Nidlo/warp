<?php

declare(strict_types=1);

use App\Sentry\PiiScrubber;
use Sentry\Event;
use Sentry\UserDataBag;

function freshEvent(): Event
{
    return Event::createEvent();
}

it('redacts PII fields from request.data', function () {
    $event = freshEvent();
    $event->setRequest([
        'url' => 'https://api.nidlo.com/graphql',
        'method' => 'POST',
        'data' => [
            'query' => 'mutation Login { ... }',
            'variables' => [
                'phone' => '+233241234567',
                'email' => 'kofi@example.com',
                'first_name' => 'Kofi',
                'last_name' => 'Mensah',
                'otp' => '123456',
                'order_id' => 'ord-123',
            ],
        ],
    ]);

    (new PiiScrubber)->scrub($event);

    $data = $event->getRequest()['data'];
    expect($data['variables']['phone'])->toBe(PiiScrubber::REDACTED);
    expect($data['variables']['email'])->toBe(PiiScrubber::REDACTED);
    expect($data['variables']['first_name'])->toBe(PiiScrubber::REDACTED);
    expect($data['variables']['last_name'])->toBe(PiiScrubber::REDACTED);
    expect($data['variables']['otp'])->toBe(PiiScrubber::REDACTED);

    // Non-PII fields stay intact — we don't want a blanket nuke.
    expect($data['query'])->toBe('mutation Login { ... }');
    expect($data['variables']['order_id'])->toBe('ord-123');
});

it('drops session cookies and auth headers', function () {
    $event = freshEvent();
    $event->setRequest([
        'cookies' => [
            'XSRF-TOKEN' => 'secret-csrf',
            'stitchhub-session' => 'sess-abc',
        ],
        'headers' => [
            'Authorization' => 'Bearer 1|abcdefg',
            'Cookie' => 'stitchhub-session=sess-abc',
            'X-XSRF-TOKEN' => 'secret-csrf',
            'User-Agent' => 'Mozilla/5.0',
        ],
    ]);

    (new PiiScrubber)->scrub($event);

    $request = $event->getRequest();
    expect($request['cookies'])->toBe(PiiScrubber::REDACTED);
    expect($request['headers']['Authorization'])->toBe(PiiScrubber::REDACTED);
    expect($request['headers']['Cookie'])->toBe(PiiScrubber::REDACTED);
    expect($request['headers']['X-XSRF-TOKEN'])->toBe(PiiScrubber::REDACTED);
    // Non-PII headers stay.
    expect($request['headers']['User-Agent'])->toBe('Mozilla/5.0');
});

it('strips email / ip / username from user context, keeping only id', function () {
    $event = freshEvent();
    $user = new UserDataBag;
    $user->setId('user-uuid-123');
    $user->setEmail('kofi@example.com');
    $user->setIpAddress('203.0.113.5');
    $user->setUsername('kofim');
    $event->setUser($user);

    (new PiiScrubber)->scrub($event);

    $clean = $event->getUser();
    expect($clean->getId())->toBe('user-uuid-123');
    expect($clean->getEmail())->toBeNull();
    expect($clean->getIpAddress())->toBeNull();
    expect($clean->getUsername())->toBeNull();
});

it('walks nested arrays recursively when scrubbing extra context', function () {
    $event = freshEvent();
    $event->setExtra([
        'order' => [
            'id' => 'ord-1',
            'client' => [
                'phone' => '+233241234567',
                'email' => 'a@b.com',
            ],
        ],
    ]);

    (new PiiScrubber)->scrub($event);

    $extra = $event->getExtra();
    expect($extra['order']['client']['phone'])->toBe(PiiScrubber::REDACTED);
    expect($extra['order']['client']['email'])->toBe(PiiScrubber::REDACTED);
    expect($extra['order']['id'])->toBe('ord-1');
});

it('scrubs PII keys from the URL query string', function () {
    $event = freshEvent();
    $event->setRequest([
        'query_string' => 'reference=STITCH-1&phone=%2B233241234567&page=2',
    ]);

    (new PiiScrubber)->scrub($event);

    $qs = $event->getRequest()['query_string'];
    parse_str($qs, $parsed);
    expect($parsed['phone'])->toBe(PiiScrubber::REDACTED);
    expect($parsed['reference'])->toBe('STITCH-1');
    expect($parsed['page'])->toBe('2');
});

it('is registered as Sentry before_send via config', function () {
    expect(config('sentry.before_send'))
        ->toBe([PiiScrubber::class, 'handle']);
});

it('handle() is a valid static callable matching Sentry signature', function () {
    expect(is_callable([PiiScrubber::class, 'handle']))->toBeTrue();

    $event = freshEvent();
    $event->setRequest(['data' => ['phone' => '+233241234567']]);

    /** @var Event $result */
    $result = call_user_func([PiiScrubber::class, 'handle'], $event, null);

    expect($result)->toBeInstanceOf(Event::class);
    expect($result->getRequest()['data']['phone'])->toBe(PiiScrubber::REDACTED);
});
