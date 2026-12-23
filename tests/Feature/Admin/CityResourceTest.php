<?php

declare(strict_types=1);

use App\Filament\Resources\CityResource;
use App\Filament\Resources\CityResource\Pages\CreateCity;
use App\Filament\Resources\CityResource\Pages\ListCities;
use App\Models\AuditLog;
use App\Models\City;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Permission::firstOrCreate(['name' => 'user.view', 'guard_name' => 'web']);

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    $this->accra = City::query()->create([
        'name' => 'Accra',
        'country_code' => 'GH',
        'is_default' => true,
        'is_pending' => false,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('allows exactly the edit_default bulk action', function (): void {
    $bulkActions = CityResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions();

    expect($bulkActions)->toHaveCount(1);
    expect(array_values($bulkActions)[0]->getName())->toBe('edit_default');
});

it('renders the list', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ListCities::class)
        ->assertCanSeeTableRecords([$this->accra]);
});

it('audit-logs city creation', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreateCity::class)
        ->fillForm([
            'name' => 'Kumasi',
            'country_code' => 'GH',
            'is_default' => false,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(City::query()->where('name', 'Kumasi')->first())->not->toBeNull();

    $log = AuditLog::query()->where('action', 'city.created')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['name'])->toBe('Kumasi');
    expect($log->metadata['country_code'])->toBe('GH');
});

it('denies city mutations to support role (Policy)', function (): void {
    expect($this->support->can('create', City::class))->toBeFalse();
    expect($this->support->can('update', $this->accra))->toBeFalse();
    expect($this->support->can('delete', $this->accra))->toBeFalse();

    expect($this->admin->can('create', City::class))->toBeTrue();
    expect($this->admin->can('update', $this->accra))->toBeTrue();
    expect($this->admin->can('delete', $this->accra))->toBeTrue();
});

it('flags a pending city and requires a name on create', function (): void {
    $pending = City::query()->create([
        'name' => 'Ho',
        'country_code' => 'GH',
        'is_default' => false,
        'is_pending' => true,
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListCities::class)
        ->assertCanSeeTableRecords([$pending])
        ->assertSeeHtml('fi-color-warning');

    Livewire\Livewire::test(CreateCity::class)
        ->fillForm(['name' => null, 'country_code' => 'GH'])
        ->call('create')
        ->assertHasFormErrors(['name' => 'required']);
});
