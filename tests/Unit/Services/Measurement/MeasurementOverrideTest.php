<?php

declare(strict_types=1);

use App\Services\Measurement\MeasurementPhotoStorage;
use App\Services\Measurement\MeasurementService;
use App\Services\Measurement\UnitConverter;
use App\Services\Media\ImageKitService;

beforeEach(function () {
    // MeasurementPhotoStorage is only used by `delete()` and `create()`'s
    // photo path; the pure-function `computeOverrides` tests below never
    // exercise it, so the underlying ImageKitService can be a no-op.
    $photoStorage = new MeasurementPhotoStorage(new ImageKitService(null));
    $this->service = new MeasurementService(new UnitConverter, $photoStorage);
});

it('returns an empty diff when baseline matches current', function () {
    $baseline = ['upper_body' => ['bust' => 914, 'waist' => 720]];
    $current = ['upper_body' => ['bust' => 914, 'waist' => 720]];

    expect($this->service->computeOverrides($baseline, $current))->toBe([]);
});

it('captures a single field that changed', function () {
    $baseline = ['upper_body' => ['bust' => 914, 'waist' => 720]];
    $current = ['upper_body' => ['bust' => 940, 'waist' => 720]];

    expect($this->service->computeOverrides($baseline, $current))
        ->toBe(['upper_body' => ['bust' => 940]]);
});

it('captures changes across multiple sections', function () {
    $baseline = [
        'upper_body' => ['bust' => 914, 'waist' => 720],
        'lower_body' => ['hips' => 1000],
    ];
    $current = [
        'upper_body' => ['bust' => 914, 'waist' => 740],
        'lower_body' => ['hips' => 1010],
    ];

    expect($this->service->computeOverrides($baseline, $current))->toBe([
        'upper_body' => ['waist' => 740],
        'lower_body' => ['hips' => 1010],
    ]);
});

it('treats a newly added field in current as an override', function () {
    $baseline = ['upper_body' => ['bust' => 914]];
    $current = ['upper_body' => ['bust' => 914, 'waist' => 720]];

    expect($this->service->computeOverrides($baseline, $current))
        ->toBe(['upper_body' => ['waist' => 720]]);
});

it('treats a field cleared to null as an override', function () {
    $baseline = ['upper_body' => ['bust' => 914, 'waist' => 720]];
    $current = ['upper_body' => ['bust' => 914, 'waist' => null]];

    expect($this->service->computeOverrides($baseline, $current))
        ->toBe(['upper_body' => ['waist' => null]]);
});

it('treats a removed field as an override (current = null)', function () {
    $baseline = ['upper_body' => ['bust' => 914, 'waist' => 720]];
    $current = ['upper_body' => ['bust' => 914]];

    // Removing the field is semantically the same as clearing it — both
    // come out as null in the override.
    expect($this->service->computeOverrides($baseline, $current))
        ->toBe(['upper_body' => ['waist' => null]]);
});

it('drops sections that have no changes', function () {
    $baseline = [
        'upper_body' => ['bust' => 914],
        'lower_body' => ['hips' => 1000],
    ];
    $current = [
        'upper_body' => ['bust' => 940],
        'lower_body' => ['hips' => 1000],
    ];

    expect($this->service->computeOverrides($baseline, $current))
        ->toBe(['upper_body' => ['bust' => 940]]);
});

it('handles entirely new sections in current', function () {
    $baseline = ['upper_body' => ['bust' => 914]];
    $current = [
        'upper_body' => ['bust' => 914],
        'vertical' => ['full_height' => 1700],
    ];

    expect($this->service->computeOverrides($baseline, $current))
        ->toBe(['vertical' => ['full_height' => 1700]]);
});
