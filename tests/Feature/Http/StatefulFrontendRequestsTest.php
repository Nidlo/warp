<?php

declare(strict_types=1);

use App\Http\Middleware\StatefulFrontendRequests;

it('does NOT force-override session.same_site (unlike the vendor middleware)', function () {
    // Vendor `EnsureFrontendRequestsAreStateful::configureSecureCookieSessions`
    // hardcodes `session.same_site = lax`, which silently ignores the
    // `SESSION_SAME_SITE` env var. Our subclass no-ops that hook so a
    // cross-scheme/cross-subdomain SPA setup (FE on http://app.test:3000,
    // BE on https://api.app.test) can ship `SESSION_SAME_SITE=none` and
    // have the session cookie actually round-trip on subsequent fetches.
    config(['session.same_site' => 'none', 'session.http_only' => false]);

    $middleware = new StatefulFrontendRequests;
    $reflection = new ReflectionMethod($middleware, 'configureSecureCookieSessions');
    $reflection->setAccessible(true);
    $reflection->invoke($middleware);

    expect(config('session.same_site'))->toBe('none');
    expect(config('session.http_only'))->toBe(false);
});
