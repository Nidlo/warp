<?php

declare(strict_types=1);

use App\Filament\Resources\PaymentSurchargeRateResource\Pages\CreatePaymentSurchargeRate;
use App\Filament\Resources\PaymentSurchargeRateResource\Pages\EditPaymentSurchargeRate;
use App\Filament\Resources\PaymentSurchargeRateResource\Pages\ListPaymentSurchargeRates;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\PaymentSurchargeRate;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Permission::firstOrCreate(['name' => 'payout.retry', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'user.view', 'guard_name' => 'web']);

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view']);
    $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $finance->syncPermissions(['payout.retry', 'user.view']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->finance = User::factory()->create();
    $this->finance->assignRole('finance');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    // The country dropdown filters on Country::active(); seed the
    // two countries the create test uses.
    Country::query()->updateOrCreate(['iso2' => 'GH'], [
        'name' => 'Ghana',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'is_active' => true,
    ]);
    Country::query()->updateOrCreate(['iso2' => 'NG'], [
        'name' => 'Nigeria',
        'iso3' => 'NGA',
        'phone_code' => '234',
        'is_active' => true,
    ]);

    $this->ghRate = PaymentSurchargeRate::query()->create([
        'country_code' => 'GH',
        'nidlo_margin_bps' => 200,
        'nidlo_margin_cap_pesewas' => 2000,
        'is_active' => true,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('renders the list for finance users', function (): void {
    $this->actingAs($this->finance);

    Livewire\Livewire::test(ListPaymentSurchargeRates::class)
        ->assertCanSeeTableRecords([$this->ghRate]);
});

it('creates a new country rate + writes an audit log + busts the cache', function (): void {
    $this->actingAs($this->admin);

    Cache::put('payment_surcharge_rate:NG', 'stale', 300);

    Livewire\Livewire::test(CreatePaymentSurchargeRate::class)
        ->fillForm([
            'country_code' => 'NG',
            'nidlo_margin_bps' => 250,
            'nidlo_margin_cap_pesewas' => 3000,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = PaymentSurchargeRate::query()->where('country_code', 'NG')->first();
    expect($created)->not->toBeNull()
        ->and((int) $created->nidlo_margin_bps)->toBe(250)
        ->and((int) $created->nidlo_margin_cap_pesewas)->toBe(3000);

    expect(Cache::has('payment_surcharge_rate:NG'))->toBeFalse();

    $log = AuditLog::query()->where('action', 'payment_surcharge_rate.created')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['country_code'])->toBe('NG');
});

it('edits a country rate + busts the cache', function (): void {
    $this->actingAs($this->admin);

    Cache::put('payment_surcharge_rate:GH', 'stale', 300);

    Livewire\Livewire::test(EditPaymentSurchargeRate::class, ['record' => $this->ghRate->id])
        ->fillForm([
            'country_code' => 'GH',
            'nidlo_margin_bps' => 300,
            'nidlo_margin_cap_pesewas' => 2500,
            'is_active' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->ghRate->refresh();
    expect((int) $this->ghRate->nidlo_margin_bps)->toBe(300);
    expect(Cache::has('payment_surcharge_rate:GH'))->toBeFalse();

    $log = AuditLog::query()->where('action', 'payment_surcharge_rate.updated')->first();
    expect($log)->not->toBeNull();
});

it('denies support role from mutating surcharge rates (Policy)', function (): void {
    expect($this->support->can('create', PaymentSurchargeRate::class))->toBeFalse();
    expect($this->support->can('update', $this->ghRate))->toBeFalse();
    expect($this->support->can('delete', $this->ghRate))->toBeFalse();

    expect($this->finance->can('create', PaymentSurchargeRate::class))->toBeTrue();
    expect($this->finance->can('update', $this->ghRate))->toBeTrue();
    expect($this->finance->can('delete', $this->ghRate))->toBeTrue();

    expect($this->admin->can('create', PaymentSurchargeRate::class))->toBeTrue();
});

it('rejects duplicate country_code (DB unique + form unique)', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreatePaymentSurchargeRate::class)
        ->fillForm([
            'country_code' => 'GH',
            'nidlo_margin_bps' => 100,
            'nidlo_margin_cap_pesewas' => 1000,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['country_code']);
});

it('shows the margin as a percentage while typing and requires it', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreatePaymentSurchargeRate::class)
        ->fillForm(['nidlo_margin_bps' => 250])
        ->assertSee('= 2.50%')
        ->fillForm([
            'country_code' => 'NG',
            'nidlo_margin_bps' => null,
            'nidlo_margin_cap_pesewas' => 2000,
        ])
        ->call('create')
        ->assertHasFormErrors(['nidlo_margin_bps' => 'required']);
});
