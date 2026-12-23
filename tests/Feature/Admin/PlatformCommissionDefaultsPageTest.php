<?php

declare(strict_types=1);

use App\Filament\Pages\System\PlatformCommissionDefaultsPage;
use App\Models\AuditLog;
use App\Models\PlatformFeeOverride;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Payment\FeeService;
use App\Services\Payment\PlatformCommissionDefaults;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Permission::firstOrCreate(['name' => 'payout.retry', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'user.view', 'guard_name' => 'web']);

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $finance->syncPermissions(['payout.retry', 'user.view']);
    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->finance = User::factory()->create();
    $this->finance->assignRole('finance');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('seeds the form from config/fees.php when no SystemSetting row exists', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(PlatformCommissionDefaultsPage::class)
        ->assertFormSet([
            'rate_percent' => (int) config('fees.default_rate', 10),
            'minimum_pesewas' => (int) config('fees.minimum_fee', 100),
        ]);
});

it('persists the new defaults + writes an audit log', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(PlatformCommissionDefaultsPage::class)
        ->fillForm([
            'rate_percent' => 0,
            'minimum_pesewas' => 0,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $stored = SystemSetting::get(PlatformCommissionDefaults::SETTING_KEY);
    expect($stored['rate_percent'])->toBe(0);
    expect($stored['minimum_pesewas'])->toBe(0);

    $log = AuditLog::query()->where('action', 'platform_commission_default.updated')->first();
    expect($log)->not->toBeNull();
});

it('FeeService picks up rate=0 from SystemSetting and pays designer in full', function (): void {
    SystemSetting::put(PlatformCommissionDefaults::SETTING_KEY, [
        'rate_percent' => 0,
        'minimum_pesewas' => 0,
    ]);

    $designer = User::factory()->create();
    $result = app(FeeService::class)->calculateFee(10_000, $designer->id);

    expect($result['fee'])->toBe(0);
    expect($result['rate'])->toBe(0);
    expect($result['net'])->toBe(10_000);
});

it('FeeService skips the minimum-fee floor when the rate is 0 (designer-keeps-all policy)', function (): void {
    // Minimum is 100 pesewas (1 GHS) but rate is 0 - the floor must
    // not apply, otherwise we accidentally claw back 1 GHS.
    SystemSetting::put(PlatformCommissionDefaults::SETTING_KEY, [
        'rate_percent' => 0,
        'minimum_pesewas' => 100,
    ]);

    $designer = User::factory()->create();
    $result = app(FeeService::class)->calculateFee(50, $designer->id);

    expect($result['fee'])->toBe(0);
    expect($result['net'])->toBe(50);
});

it('FeeService still applies per-designer override on top of the default', function (): void {
    // Even if global default is 0%, an explicit per-designer
    // override (e.g. 5%) wins.
    SystemSetting::put(PlatformCommissionDefaults::SETTING_KEY, [
        'rate_percent' => 0,
        'minimum_pesewas' => 0,
    ]);

    $designer = User::factory()->create();
    PlatformFeeOverride::create([
        'designer_id' => $designer->id,
        'rate' => 5,
        'reason' => 'pilot partner deal',
    ]);

    $result = app(FeeService::class)->calculateFee(10_000, $designer->id);

    expect($result['rate'])->toBe(5);
    expect($result['fee'])->toBe(500);
    expect($result['net'])->toBe(9_500);
});

it('denies support role from accessing the defaults page', function (): void {
    $this->actingAs($this->support);
    expect(PlatformCommissionDefaultsPage::canAccess())->toBeFalse();
});

it('allows finance role to access the defaults page', function (): void {
    $this->actingAs($this->finance);
    expect(PlatformCommissionDefaultsPage::canAccess())->toBeTrue();
});

it('flags the commission rate as required when it is cleared before saving', function (): void {
    $this->actingAs($this->finance);

    Livewire\Livewire::test(PlatformCommissionDefaultsPage::class)
        ->fillForm(['rate_percent' => null])
        ->call('save')
        ->assertHasFormErrors(['rate_percent' => 'required']);
});
