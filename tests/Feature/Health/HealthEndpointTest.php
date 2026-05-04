<?php

declare(strict_types=1);

it('returns JSON 200 with minimal status payload', function () {
    $response = $this->get('/up');

    $response->assertOk();
    $response->assertHeader('Content-Type', 'application/json');
    expect($response->json())->toBe(['status' => 'ok']);
});

it('does not leak the app name (avoid handing the brand to scanners)', function () {
    $response = $this->get('/up');

    expect($response->getContent())->not->toContain(config('app.name'));
    expect($response->getContent())->not->toContain('Laravel');
});

it('does not allocate a session or set XSRF cookies', function () {
    $response = $this->get('/up');

    // Probes hit /up frequently; if every probe sets cookies, the session
    // table grows unbounded and the LB starts shipping cookies on every poll.
    $cookies = $response->headers->getCookies();
    $cookieNames = array_map(fn ($c) => $c->getName(), $cookies);

    expect($cookieNames)->not->toContain('XSRF-TOKEN');
    expect($cookieNames)->not->toContain(config('session.cookie'));
});

it('payload is a tight JSON body', function () {
    $response = $this->get('/up');

    // The default Laravel `health: '/up'` HTML view is ~1.8KB; our lean
    // version should stay under 200 bytes so the LB probe budget is small.
    expect(strlen($response->getContent()))->toBeLessThan(200);
});
