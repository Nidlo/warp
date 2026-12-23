<?php

declare(strict_types=1);

use App\Filament\Resources\CountryResource;
use App\Filament\Resources\CountryResource\Pages\CreateCountry;
use App\Filament\Resources\CountryResource\Pages\ListCountries;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    $this->ghana = Country::query()->create([
        'name' => 'Ghana',
        'iso2' => 'GH',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'region' => 'Africa',
        'subregion' => 'Western Africa',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    Country::query()->create([
        'name' => 'Iceland',
        'iso2' => 'IS',
        'iso3' => 'ISL',
        'phone_code' => '354',
        'region' => 'Europe',
        'subregion' => 'Northern Europe',
        'is_active' => false,
        'sort_order' => 999,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('exposes no bulk actions on CountryResource', function (): void {
    expect(CountryResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('renders the country list', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ListCountries::class)
        ->assertCanSeeTableRecords(Country::all());
});

it('busts the phone-validation cache via header action and audit-logs the flush', function (): void {
    Cache::put('active_countries', collect(['GH']), 300);
    expect(Cache::has('active_countries'))->toBeTrue();

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListCountries::class)
        ->callAction('flush_phone_validation_cache');

    expect(Cache::has('active_countries'))->toBeFalse();

    $log = AuditLog::query()->where('action', 'country.phone_cache_flushed')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata['cache_key'])->toBe('active_countries');
});

it('denies country mutations to support role (Policy)', function (): void {
    expect($this->support->can('create', Country::class))->toBeFalse();
    expect($this->support->can('update', $this->ghana))->toBeFalse();
    expect($this->support->can('delete', $this->ghana))->toBeFalse();
    expect($this->support->can('flushPhoneCache', Country::class))->toBeFalse();

    expect($this->admin->can('create', Country::class))->toBeTrue();
    expect($this->admin->can('update', $this->ghana))->toBeTrue();
    expect($this->admin->can('delete', $this->ghana))->toBeTrue();
    expect($this->admin->can('flushPhoneCache', Country::class))->toBeTrue();
});

it('grants view to support role', function (): void {
    expect($this->support->can('viewAny', Country::class))->toBeTrue();
    expect($this->support->can('view', $this->ghana))->toBeTrue();
});

it('shows the flag with the ISO2 code in one column', function (): void {
    $this->ghana->update(['emoji' => '🇬🇭']);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListCountries::class)
        ->assertCanSeeTableRecords([$this->ghana])
        ->assertSee('🇬🇭 GH');
});

it('requires an ISO2 code on a new country', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreateCountry::class)
        ->fillForm([
            'name' => 'Togo',
            'iso2' => null,
            'iso3' => 'TGO',
            'phone_code' => '228',
        ])
        ->call('create')
        ->assertHasFormErrors(['iso2' => 'required']);
});
