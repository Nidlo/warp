<?php

declare(strict_types=1);

use App\Http\Middleware\LogWebhookThrottleTrips;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

it('logs a warning when the inner throttle middleware throws', function () {
    Log::spy();

    $middleware = new LogWebhookThrottleTrips;
    $request = Request::create('/api/webhooks/moolre', 'POST');
    $request->server->set('REMOTE_ADDR', '203.0.113.99');
    $request->headers->set('User-Agent', 'Moolre/1.0');

    $tripped = false;
    try {
        $middleware->handle($request, function () {
            throw new ThrottleRequestsException('rate-limited');
        });
    } catch (ThrottleRequestsException $e) {
        $tripped = true;
    }

    expect($tripped)->toBeTrue();

    Log::shouldHaveReceived('warning')->with(
        'Webhook throttle tripped',
        Mockery::on(fn ($ctx) => is_array($ctx)
            && $ctx['path'] === 'api/webhooks/moolre'
            && $ctx['ip'] === '203.0.113.99'
            && $ctx['user_agent'] === 'Moolre/1.0'),
    );
});

it('logs a warning when an inner layer returns a 429 without throwing', function () {
    Log::spy();

    $middleware = new LogWebhookThrottleTrips;
    $request = Request::create('/api/webhooks/paystack', 'POST');

    $response = $middleware->handle($request, fn () => new Response('Too Many', 429));

    expect($response->getStatusCode())->toBe(429);

    Log::shouldHaveReceived('warning')->with(
        'Webhook throttle tripped',
        Mockery::on(fn ($ctx) => $ctx['path'] === 'api/webhooks/paystack'),
    );
});

it('does not log when the request succeeds', function () {
    Log::spy();

    $middleware = new LogWebhookThrottleTrips;
    $request = Request::create('/api/webhooks/moolre', 'POST');

    $response = $middleware->handle($request, fn () => new Response('OK', 200));

    expect($response->getStatusCode())->toBe(200);

    Log::shouldNotHaveReceived('warning');
});
