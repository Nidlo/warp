<?php

declare(strict_types=1);

use App\Services\Measurement\MeasurementPhotoStorage;
use App\Services\Measurement\MeasurementService;
use App\Services\Measurement\UnitConverter;
use App\Services\Media\ImageKitService;

beforeEach(function () {
    $photoStorage = new MeasurementPhotoStorage(new ImageKitService(null));
    $this->service = new MeasurementService(new UnitConverter, $photoStorage);
});

it('returns an empty list when nothing changed', function () {
    $deltas = $this->service->compareDataMm(
        ['upper_body' => ['bust' => 914, 'waist' => 720]],
        ['upper_body' => ['bust' => 914, 'waist' => 720]],
    );
    expect($deltas)->toBe([]);
});

it('classifies a tiny drift as auto-tier', function () {
    // 12mm < 13mm threshold → auto
    $deltas = $this->service->compareDataMm(
        ['upper_body' => ['bust' => 914]],
        ['upper_body' => ['bust' => 926]],
    );
    expect($deltas)->toHaveCount(1);
    expect($deltas[0]['tier'])->toBe(MeasurementService::TIER_AUTO);
    expect($deltas[0]['deltaMm'])->toBe(12);
});

it('classifies a moderate change as prompt-tier', function () {
    // 25mm sits between 13mm (auto) and 51mm (reject)
    $deltas = $this->service->compareDataMm(
        ['upper_body' => ['bust' => 914]],
        ['upper_body' => ['bust' => 939]],
    );
    expect($deltas[0]['tier'])->toBe(MeasurementService::TIER_PROMPT);
});

it('classifies a huge change as reject-tier', function () {
    // 60mm ≥ 51mm threshold → reject (likely AI failure)
    $deltas = $this->service->compareDataMm(
        ['upper_body' => ['bust' => 914]],
        ['upper_body' => ['bust' => 974]],
    );
    expect($deltas[0]['tier'])->toBe(MeasurementService::TIER_REJECT);
});

it('treats null-to-value transitions as prompt with null delta', function () {
    $deltas = $this->service->compareDataMm(
        ['upper_body' => ['bust' => null]],
        ['upper_body' => ['bust' => 914]],
    );
    expect($deltas[0]['tier'])->toBe(MeasurementService::TIER_PROMPT);
    expect($deltas[0]['deltaMm'])->toBeNull();
});

it('treats value-to-null transitions as prompt with null delta', function () {
    $deltas = $this->service->compareDataMm(
        ['upper_body' => ['bust' => 914]],
        ['upper_body' => ['bust' => null]],
    );
    expect($deltas[0]['tier'])->toBe(MeasurementService::TIER_PROMPT);
    expect($deltas[0]['deltaMm'])->toBeNull();
});

it('handles negative deltas the same way as positive (absolute value)', function () {
    // Lost 25mm at the waist → still prompt-tier
    $deltas = $this->service->compareDataMm(
        ['upper_body' => ['waist' => 800]],
        ['upper_body' => ['waist' => 775]],
    );
    expect($deltas[0]['tier'])->toBe(MeasurementService::TIER_PROMPT);
    expect($deltas[0]['deltaMm'])->toBe(-25);
});

it('walks across multiple sections', function () {
    $deltas = $this->service->compareDataMm(
        ['upper_body' => ['bust' => 914], 'lower_body' => ['hips' => 1000]],
        ['upper_body' => ['bust' => 939], 'lower_body' => ['hips' => 1080]],
    );
    expect($deltas)->toHaveCount(2);
    $tiers = array_column($deltas, 'tier');
    sort($tiers);
    // bust: 25mm → prompt; hips: 80mm → reject
    expect($tiers)->toBe([MeasurementService::TIER_PROMPT, MeasurementService::TIER_REJECT]);
});

it('threshold boundary: exactly auto threshold is NOT auto', function () {
    // 13mm is the boundary — `< 13` is auto, `>= 13` is prompt
    $deltas = $this->service->compareDataMm(
        ['upper_body' => ['bust' => 914]],
        ['upper_body' => ['bust' => 927]],
    );
    expect($deltas[0]['tier'])->toBe(MeasurementService::TIER_PROMPT);
});

it('threshold boundary: exactly reject threshold IS reject', function () {
    // 51mm is the lower bound of reject
    $deltas = $this->service->compareDataMm(
        ['upper_body' => ['bust' => 914]],
        ['upper_body' => ['bust' => 965]],
    );
    expect($deltas[0]['tier'])->toBe(MeasurementService::TIER_REJECT);
});
