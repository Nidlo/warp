<?php

declare(strict_types=1);

use App\Services\Measurement\UnitConverter;

beforeEach(function () {
    $this->converter = new UnitConverter;
});

it('returns the value unchanged when source and target match', function () {
    expect($this->converter->convert(50.0, 'cm', 'cm'))->toBe(50.0);
});

it('converts cm to inches', function () {
    expect($this->converter->cmToInches(2.54))->toEqualWithDelta(1.0, 1e-6);
    expect($this->converter->cmToInches(91.44))->toEqualWithDelta(36.0, 1e-4);
});

it('converts inches to cm', function () {
    expect($this->converter->inchesToCm(1))->toEqualWithDelta(2.54, 1e-6);
    expect($this->converter->inchesToCm(36))->toEqualWithDelta(91.44, 1e-4);
});

it('converts cm to mm as integer', function () {
    expect($this->converter->cmToMm(2.5))->toBe(25);
    expect($this->converter->cmToMm(91.44))->toBe(914);
});

it('converts mm to cm as float', function () {
    expect($this->converter->mmToCm(914))->toBe(91.4);
});

it('round-trips inches through mm without integer-rounding catastrophe', function () {
    $mm = $this->converter->inchesToMm(36);
    expect($mm)->toBe(914); // 36 * 2.54 * 10 = 914.4 -> 914
    expect($this->converter->mmToInches($mm))->toEqualWithDelta(36.0, 0.05);
});

it('rejects unsupported units', function () {
    $this->converter->convert(1.0, 'feet', 'cm');
})->throws(InvalidArgumentException::class);

it('converts a full payload to mm preserving nulls and skipping non-numeric', function () {
    $data = [
        'upper_body' => [
            'bust' => 91.44,
            'waist' => null,
            'shoulder' => '40',
            'note' => 'free text',
        ],
        'lower_body' => [
            'hips' => 100.0,
        ],
    ];

    $result = $this->converter->payloadToMm($data, 'cm');

    expect($result)->toBe([
        'upper_body' => [
            'bust' => 914,
            'waist' => null,
            'shoulder' => 400,
        ],
        'lower_body' => [
            'hips' => 1000,
        ],
    ]);
});

it('converts an inches payload to mm', function () {
    $data = ['upper_body' => ['bust' => 36]];

    $result = $this->converter->payloadToMm($data, 'inches');

    expect($result['upper_body']['bust'])->toBe(914);
});
