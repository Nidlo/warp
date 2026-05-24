<?php

declare(strict_types=1);

use App\Models\DesignerPaymentSurchargeRate;
use App\Models\PaymentSurchargeRate;
use App\Models\User;
use App\Services\Payment\SurchargeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();

    PaymentSurchargeRate::updateOrCreate(
        ['country_code' => 'GH'],
        [
            'nidlo_margin_bps' => 200,
            'nidlo_margin_cap_pesewas' => 2000,
            'is_active' => true,
        ],
    );
});

it('applies the country baseline 2% margin under the cap', function () {
    $svc = app(SurchargeService::class);
    $result = $svc->calculate(linkAmountPesewas: 10_000, countryCode: 'GH');

    // 10,000 pesewas × 2% = 200 pesewas (GHS 2)
    expect($result['nidloMarginPesewas'])->toBe(200);
    expect($result['totalChargedPesewas'])->toBe(10_200);
});

it('caps the margin at the cap value for large amounts', function () {
    $svc = app(SurchargeService::class);
    // 200,000 pesewas (GHS 2000) × 2% = 4000 pesewas but capped at 2000
    $result = $svc->calculate(linkAmountPesewas: 200_000, countryCode: 'GH');

    expect($result['nidloMarginPesewas'])->toBe(2_000);
    expect($result['totalChargedPesewas'])->toBe(202_000);
});

it('uses ceil so small amounts never under-recover', function () {
    $svc = app(SurchargeService::class);
    // 5 pesewas × 2% = 0.1 → ceil to 1
    $result = $svc->calculate(linkAmountPesewas: 5, countryCode: 'GH');

    expect($result['nidloMarginPesewas'])->toBe(1);
    expect($result['totalChargedPesewas'])->toBe(6);
});

it('falls back to the SystemSetting default when no country row exists', function () {
    \App\Models\SystemSetting::put('payment.surcharge.default', [
        'nidlo_margin_bps' => 300,
        'nidlo_margin_cap_pesewas' => 3000,
    ]);

    $svc = app(SurchargeService::class);
    $result = $svc->calculate(linkAmountPesewas: 10_000, countryCode: 'XX');

    // 3% of 10000 = 300 (under the cap)
    expect($result['nidloMarginPesewas'])->toBe(300);
    expect($result['totalChargedPesewas'])->toBe(10_300);
});

it('falls back to the hardcoded constant default when no SystemSetting + no country row exists', function () {
    // Constants are 200 bps / 2000 cap on a country code never seeded.
    $svc = app(SurchargeService::class);
    $result = $svc->calculate(linkAmountPesewas: 10_000, countryCode: 'XX');

    expect($result['nidloMarginPesewas'])->toBe(200);
    expect($result['totalChargedPesewas'])->toBe(10_200);
});

it('returns zero surcharge when country row is inactive (deliberate disable, no fallback)', function () {
    PaymentSurchargeRate::query()
        ->where('country_code', 'GH')
        ->update(['is_active' => false]);
    Cache::flush();

    $svc = app(SurchargeService::class);
    $result = $svc->calculate(linkAmountPesewas: 10_000, countryCode: 'GH');

    expect($result['nidloMarginPesewas'])->toBe(0);
});

it('respects a per-designer rate override', function () {
    $designer = User::factory()->designer()->create();
    DesignerPaymentSurchargeRate::create([
        'designer_id' => $designer->id,
        'nidlo_margin_bps' => 500, // 5%
        'nidlo_margin_cap_pesewas' => null, // inherit cap
    ]);

    $svc = app(SurchargeService::class);
    $result = $svc->calculate(
        linkAmountPesewas: 10_000,
        countryCode: 'GH',
        designerId: $designer->id,
    );

    // 5% of 10000 = 500
    expect($result['nidloMarginPesewas'])->toBe(500);
});

it('respects a per-designer cap override while inheriting bps', function () {
    $designer = User::factory()->designer()->create();
    DesignerPaymentSurchargeRate::create([
        'designer_id' => $designer->id,
        'nidlo_margin_bps' => null,
        'nidlo_margin_cap_pesewas' => 500, // GHS 5 cap (lower than country)
    ]);

    $svc = app(SurchargeService::class);
    // 200,000 × 2% = 4000, but capped at the override 500
    $result = $svc->calculate(
        linkAmountPesewas: 200_000,
        countryCode: 'GH',
        designerId: $designer->id,
    );

    expect($result['nidloMarginPesewas'])->toBe(500);
});

it('falls back to the country baseline when designer has no override row', function () {
    $designer = User::factory()->designer()->create();

    $svc = app(SurchargeService::class);
    $result = $svc->calculate(
        linkAmountPesewas: 10_000,
        countryCode: 'GH',
        designerId: $designer->id,
    );

    expect($result['nidloMarginPesewas'])->toBe(200);
});
