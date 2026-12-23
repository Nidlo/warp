<?php

declare(strict_types=1);

use App\Filament\Resources\BlueprintOptionResource\Pages\CreateBlueprintOption;
use App\Filament\Resources\BlueprintOptionResource\Pages\ListBlueprintOptions;
use App\Models\BlueprintOption;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('flags a user-submitted option as pending on the list', function (): void {
    $pending = BlueprintOption::query()->create([
        'category' => 'fabric_type',
        'value' => 'adinkra_print',
        'label' => 'Adinkra print',
        'is_active' => true,
        'is_pending' => true,
        'is_default' => false,
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListBlueprintOptions::class)
        ->assertCanSeeTableRecords([$pending])
        ->assertSee('Pending')
        ->assertSeeHtml('fi-color-warning');
});

it('requires a label on a new option', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreateBlueprintOption::class)
        ->fillForm([
            'category' => 'fabric_type',
            'label' => null,
            'value' => 'kente',
        ])
        ->call('create')
        ->assertHasFormErrors(['label' => 'required']);
});
