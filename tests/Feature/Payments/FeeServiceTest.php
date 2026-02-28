<?php

declare(strict_types=1);

use App\Models\PlatformFeeOverride;
use App\Models\User;
use App\Services\Payment\FeeService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->feeService = new FeeService();
});

it('calculates fee using default rate', function () {
    $designer = User::factory()->create();

    $result = $this->feeService->calculateFee(10000, $designer->id);

    expect($result['rate'])->toBe(10)
        ->and($result['fee'])->toBe(1000)
        ->and($result['net'])->toBe(9000);
});

it('uses designer-specific override rate when set', function () {
    $designer = User::factory()->create();

    PlatformFeeOverride::create([
        'designer_id' => $designer->id,
        'rate' => 5,
        'reason' => 'Early adopter discount',
    ]);

    $result = $this->feeService->calculateFee(10000, $designer->id);

    expect($result['rate'])->toBe(5)
        ->and($result['fee'])->toBe(500)
        ->and($result['net'])->toBe(9500);
});

it('enforces minimum fee', function () {
    $designer = User::factory()->create();

    // 500 pesewas * 10% = 50 pesewas, but minimum is 100
    $result = $this->feeService->calculateFee(500, $designer->id);

    expect($result['fee'])->toBe(100)
        ->and($result['net'])->toBe(400);
});

it('caps fee at amount when amount is very small', function () {
    $designer = User::factory()->create();

    // 50 pesewas — fee would be 100 (minimum), capped at 50
    $result = $this->feeService->calculateFee(50, $designer->id);

    expect($result['fee'])->toBe(50)
        ->and($result['net'])->toBe(0);
});

it('returns correct rate from getFeeRate for designer without override', function () {
    $designer = User::factory()->create();

    expect($this->feeService->getFeeRate($designer->id))->toBe(10);
});

it('returns override rate from getFeeRate', function () {
    $designer = User::factory()->create();

    PlatformFeeOverride::create([
        'designer_id' => $designer->id,
        'rate' => 15,
        'reason' => 'Premium tier',
    ]);

    expect($this->feeService->getFeeRate($designer->id))->toBe(15);
});
