<?php

declare(strict_types=1);

use App\Filament\Resources\SpecializationResource;
use App\Filament\Resources\SpecializationResource\Pages\CreateSpecialization;
use App\Filament\Resources\SpecializationResource\Pages\ListSpecializations;
use App\Models\AuditLog;
use App\Models\Specialization;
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

    $this->kaba = Specialization::query()->create([
        'name' => 'Kaba & Slit',
        'slug' => 'kaba-and-slit',
        'is_default' => true,
        'is_quick_filter' => true,
        'is_pending' => false,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('allows exactly the edit_quick_filter bulk action', function (): void {
    $bulkActions = SpecializationResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions();

    expect($bulkActions)->toHaveCount(1);
    expect(array_values($bulkActions)[0]->getName())->toBe('edit_quick_filter');
});

it('renders the list', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ListSpecializations::class)
        ->assertCanSeeTableRecords([$this->kaba]);
});

it('auto-generates slug from name on create', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreateSpecialization::class)
        ->fillForm([
            'name' => 'Wedding Dress',
            'slug' => '',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = Specialization::query()->where('name', 'Wedding Dress')->first();
    expect($created)->not->toBeNull();
    expect($created->slug)->toBe('wedding-dress');

    $log = AuditLog::query()->where('action', 'specialization.created')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['name'])->toBe('Wedding Dress');
    expect($log->metadata['slug'])->toBe('wedding-dress');
});

it('denies specialization mutations to support role (Policy)', function (): void {
    expect($this->support->can('create', Specialization::class))->toBeFalse();
    expect($this->support->can('update', $this->kaba))->toBeFalse();
    expect($this->support->can('delete', $this->kaba))->toBeFalse();

    expect($this->admin->can('create', Specialization::class))->toBeTrue();
    expect($this->admin->can('update', $this->kaba))->toBeTrue();
    expect($this->admin->can('delete', $this->kaba))->toBeTrue();
});

it('flags a pending specialization and requires a name on create', function (): void {
    $pending = Specialization::query()->create([
        'name' => 'Agbada',
        'slug' => 'agbada',
        'is_pending' => true,
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListSpecializations::class)
        ->assertCanSeeTableRecords([$pending])
        ->assertSeeHtml('fi-color-warning');

    Livewire\Livewire::test(CreateSpecialization::class)
        ->fillForm(['name' => null])
        ->call('create')
        ->assertHasFormErrors(['name' => 'required']);
});
