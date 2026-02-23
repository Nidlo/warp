<?php

declare(strict_types=1);

use App\Services\Measurement\AiMeasurementService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

it('returns mapped measurements on successful AI response', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => [
                'shoulder_width' => 45.2,
                'chest_circumference' => 96.5,
                'waist' => 82.3,
                'neck' => 38.0,
                'arm_length' => 62.1,
                'shirt_length' => 71.0,
                'hip' => 98.7,
                'thigh_circumference' => 55.4,
                'trouser_length' => 105.3,
            ],
            'debug_info' => [],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['success'])->toBeTrue();
    expect($result['data']['upper_body']['shoulder'])->toBe(45.2);
    expect($result['data']['upper_body']['bust'])->toBe(96.5);
    expect($result['data']['upper_body']['waist'])->toBe(82.3);
    expect($result['data']['upper_body']['neck'])->toBe(38.0);
    expect($result['data']['upper_body']['arm_length'])->toBe(62.1);
    expect($result['data']['upper_body']['back_length'])->toBe(71.0);
    expect($result['data']['lower_body']['hips'])->toBe(98.7);
    expect($result['data']['lower_body']['thigh'])->toBe(55.4);
    expect($result['data']['lower_body']['inseam'])->toBe(105.3);
});

it('initialises unmapped fields as null', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => [
                'shoulder_width' => 45.0,
            ],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['success'])->toBeTrue();
    expect($result['data']['upper_body']['shoulder'])->toBe(45.0);
    expect($result['data']['upper_body']['bicep'])->toBeNull();
    expect($result['data']['lower_body']['ankle'])->toBeNull();
    expect($result['data']['vertical']['full_height'])->toBeNull();
});

it('sends side image and height when provided', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => ['shoulder_width' => 44.0],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        frontImage: UploadedFile::fake()->image('front.jpg', 640, 480),
        sideImage: UploadedFile::fake()->image('side.jpg', 640, 480),
        heightCm: 175.5,
    );

    expect($result['success'])->toBeTrue();

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/upload_images')
            && $request->hasFile('front')
            && $request->hasFile('left_side');
    });
});

it('returns error on non-successful HTTP response', function () {
    Http::fake([
        '*/upload_images' => Http::response('Internal Server Error', 500),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['success'])->toBeFalse();
    expect($result['error'])->toContain('returned an error');
});

it('returns error on connection failure', function () {
    Http::fake(function () {
        throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
    });

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['success'])->toBeFalse();
    expect($result['error'])->toContain('unavailable');
});

it('ignores non-numeric values in the API response', function () {
    Http::fake([
        '*/upload_images' => Http::response([
            'measurements' => [
                'shoulder_width' => 'invalid',
                'waist' => 82.3,
            ],
        ]),
    ]);

    $service = app(AiMeasurementService::class);
    $result = $service->extractMeasurements(
        UploadedFile::fake()->image('front.jpg', 640, 480),
    );

    expect($result['success'])->toBeTrue();
    expect($result['data']['upper_body']['shoulder'])->toBeNull();
    expect($result['data']['upper_body']['waist'])->toBe(82.3);
});
