<?php

declare(strict_types=1);

use App\Services\Payment\MoolreService;

/**
 * Reflection-based unit tests on the private pesewasToGhs() helper. Direct
 * unit coverage here is more reliable than asserting via the full HTTP
 * lifecycle, and pins the wire-format contract Moolre depends on.
 *
 * (BE-NIDLO-PAY / BE-M6)
 */
function pesewasToGhs(int $pesewas): string
{
    $svc = app(MoolreService::class);
    $reflection = new ReflectionClass($svc);
    $method = $reflection->getMethod('pesewasToGhs');
    $method->setAccessible(true);

    return $method->invoke($svc, $pesewas);
}

it('formats whole-cedi amounts with .00 cents', function () {
    expect(pesewasToGhs(15000))->toBe('150.00');
    expect(pesewasToGhs(100))->toBe('1.00');
    expect(pesewasToGhs(0))->toBe('0.00');
});

it('preserves cents byte-for-byte (no IEEE-754 surprises)', function () {
    // The classic float-rounding minefield: 0.1 + 0.2 + 0.7 stuff.
    // Returning a string means none of that arithmetic happens.
    expect(pesewasToGhs(15099))->toBe('150.99');
    expect(pesewasToGhs(15001))->toBe('150.01');
    expect(pesewasToGhs(1))->toBe('0.01');
});

it('zero-pads single-digit cents (Moolre wants two decimals)', function () {
    expect(pesewasToGhs(105))->toBe('1.05');
    expect(pesewasToGhs(1009))->toBe('10.09');
});

it('handles large amounts in millions of pesewas', function () {
    // 100_000 GHS deposit → 10_000_000 pesewas
    expect(pesewasToGhs(10_000_000))->toBe('100000.00');
});

it('returns a string (not a float that JSON-encodes inconsistently)', function () {
    expect(pesewasToGhs(15000))->toBeString();
});
