<?php

declare(strict_types=1);

use App\Filament\Pages\System\PaymentSurchargeDefaultsPage;
use App\Models\AuditLog;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Payment\SurchargeDefaults;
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

it('seeds the form with the fallback constants when no SystemSetting row exists', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(PaymentSurchargeDefaultsPage::class)
        ->assertFormSet([
            'nidlo_margin_bps' => SurchargeDefaults::FALLBACK_BPS,
            'nidlo_margin_cap_pesewas' => SurchargeDefaults::FALLBACK_CAP_PESEWAS,
        ]);
});

it('persists the new defaults to system_settings + writes an audit log', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(PaymentSurchargeDefaultsPage::class)
        ->fillForm([
            'nidlo_margin_bps' => 300,
            'nidlo_margin_cap_pesewas' => 3000,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $stored = SystemSetting::get(SurchargeDefaults::SETTING_KEY);
    expect($stored['nidlo_margin_bps'])->toBe(300);
    expect($stored['nidlo_margin_cap_pesewas'])->toBe(3000);

    $log = AuditLog::query()->where('action', 'payment_surcharge_default.updated')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['nidlo_margin_bps']['to'])->toBe(300);
});

it('denies support role from accessing the defaults page', function (): void {
    $this->actingAs($this->support);

    expect(PaymentSurchargeDefaultsPage::canAccess())->toBeFalse();
});

it('allows finance role to access the defaults page', function (): void {
    $this->actingAs($this->finance);

    expect(PaymentSurchargeDefaultsPage::canAccess())->toBeTrue();
});

it('flags the margin as required when it is cleared before saving', function (): void {
    $this->actingAs($this->finance);

    Livewire\Livewire::test(PaymentSurchargeDefaultsPage::class)
        ->fillForm(['nidlo_margin_bps' => null])
        ->call('save')
        ->assertHasFormErrors(['nidlo_margin_bps' => 'required']);
});
