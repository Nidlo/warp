<?php

declare(strict_types=1);

use App\Models\OrderGarmentEase;
use App\Services\Measurement\UnitConverter;
use App\Services\Order\GarmentEaseService;

beforeEach(function () {
    $this->service = new GarmentEaseService(new UnitConverter);
});

it('returns the body payload unchanged when there are no eases', function () {
    $body = ['upper_body' => ['bust' => 914]];
    $merged = $this->service->applyEasesToMm($body, []);
    expect($merged)->toEqual(['upper_body' => ['bust' => 914]]);
});

it('adds a positive ease to a body field', function () {
    $body = ['upper_body' => ['bust' => 914]];
    $ease = new OrderGarmentEase(['section' => 'upper_body', 'field' => 'bust', 'delta_mm' => 25]);

    $merged = $this->service->applyEasesToMm($body, [$ease]);
    expect($merged['upper_body']['bust'])->toBe(939);
});

it('subtracts a negative ease (taking-in)', function () {
    $body = ['upper_body' => ['waist' => 800]];
    $ease = new OrderGarmentEase(['section' => 'upper_body', 'field' => 'waist', 'delta_mm' => -50]);

    $merged = $this->service->applyEasesToMm($body, [$ease]);
    expect($merged['upper_body']['waist'])->toBe(750);
});

it('clamps a sum below zero to zero', function () {
    $body = ['upper_body' => ['waist' => 30]];
    $ease = new OrderGarmentEase(['section' => 'upper_body', 'field' => 'waist', 'delta_mm' => -100]);

    $merged = $this->service->applyEasesToMm($body, [$ease]);
    expect($merged['upper_body']['waist'])->toBe(0);
});

it('treats a missing baseline as zero (so positive ease yields the delta)', function () {
    $ease = new OrderGarmentEase(['section' => 'upper_body', 'field' => 'bust', 'delta_mm' => 25]);

    $merged = $this->service->applyEasesToMm([], [$ease]);
    expect($merged['upper_body']['bust'])->toBe(25);
});

it('applies multiple eases across sections without mutating input', function () {
    $body = [
        'upper_body' => ['bust' => 914, 'waist' => 720],
        'lower_body' => ['hips' => 1000],
    ];
    $eases = [
        new OrderGarmentEase(['section' => 'upper_body', 'field' => 'bust', 'delta_mm' => 25]),
        new OrderGarmentEase(['section' => 'lower_body', 'field' => 'hips', 'delta_mm' => 30]),
    ];

    $merged = $this->service->applyEasesToMm($body, $eases);
    expect($merged['upper_body']['bust'])->toBe(939);
    expect($merged['upper_body']['waist'])->toBe(720); // unchanged
    expect($merged['lower_body']['hips'])->toBe(1030);
    // Original is untouched
    expect($body['upper_body']['bust'])->toBe(914);
});
