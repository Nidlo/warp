<?php

declare(strict_types=1);

use App\Filament\Resources\FashionInterestResource;
use App\Filament\Resources\FashionInterestResource\Pages\CreateFashionInterest;
use App\Filament\Resources\FashionInterestResource\Pages\ListFashionInterests;
use App\Models\AuditLog;
use App\Models\FashionInterest;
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

    $this->traditional = FashionInterest::query()->create([
        'name' => 'Traditional Wear',
        'category' => 'culture',
        'is_default' => true,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('exposes no bulk actions on FashionInterestResource', function (): void {
    expect(FashionInterestResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('renders the list', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ListFashionInterests::class)
        ->assertCanSeeTableRecords([$this->traditional]);
});

it('auto-generates slug via Spatie HasSlug on create', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreateFashionInterest::class)
        ->fillForm([
            'name' => 'Bridal Wear',
            'category' => 'occasion',
            'is_default' => false,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = FashionInterest::query()->where('name', 'Bridal Wear')->first();
    expect($created)->not->toBeNull();
    expect($created->slug)->toBe('bridal-wear');

    $log = AuditLog::query()->where('action', 'fashion_interest.created')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['category'])->toBe('occasion');
});

it('denies fashion-interest mutations to support role (Policy)', function (): void {
    expect($this->support->can('create', FashionInterest::class))->toBeFalse();
    expect($this->support->can('update', $this->traditional))->toBeFalse();
    expect($this->support->can('delete', $this->traditional))->toBeFalse();

    expect($this->admin->can('create', FashionInterest::class))->toBeTrue();
    expect($this->admin->can('update', $this->traditional))->toBeTrue();
    expect($this->admin->can('delete', $this->traditional))->toBeTrue();
});

it('requires a category on a new fashion interest', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreateFashionInterest::class)
        ->fillForm(['name' => 'Ankara Prints', 'category' => null])
        ->call('create')
        ->assertHasFormErrors(['category' => 'required']);
});
