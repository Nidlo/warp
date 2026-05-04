<?php

declare(strict_types=1);

use App\Services\Payment\PaymentService;

/**
 * Pins the format contract for `PaymentService::generateReference()`.
 * Audit BE-H13 was concerned about `time()`'s 1-second resolution causing
 * collisions on bursty traffic. The current implementation uses
 * `microtime(true)` + a 4-char random suffix — these tests verify both
 * the format AND that 200 rapid calls produce 200 distinct refs.
 *
 * (BE-NIDLO-PAY-10)
 */
function generateRef(string $orderId): string
{
    $svc = app(PaymentService::class);
    $reflection = new ReflectionClass($svc);
    $method = $reflection->getMethod('generateReference');
    $method->setAccessible(true);

    return $method->invoke($svc, $orderId);
}

it('starts with NIDLO- prefix + first 8 chars of the order id', function () {
    $orderId = '019dee76-cf6f-72ed-a616-65fca912443d';
    $ref = generateRef($orderId);

    expect($ref)->toStartWith('NIDLO-019dee76-');
});

it('is collision-free across 200 rapid calls on the same order', function () {
    $orderId = '019dee76-cf6f-72ed-a616-65fca912443d';
    $refs = [];

    for ($i = 0; $i < 200; $i++) {
        $refs[] = generateRef($orderId);
    }

    // Distinct count must equal total — no two references collide even
    // when fired in a single PHP request without sleep.
    expect(count(array_unique($refs)))->toBe(200);
});

it('embeds microtime + a 4-char random suffix', function () {
    $orderId = '019dee76-cf6f-72ed-a616-65fca912443d';
    $ref = generateRef($orderId);

    // Format: NIDLO-<8 hex>-<microtime digits><4 hex random>
    expect($ref)->toMatch('/^NIDLO-019dee76-\d+[0-9a-f]{4}$/');
});
