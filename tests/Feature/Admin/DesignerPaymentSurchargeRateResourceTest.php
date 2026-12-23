<?php

declare(strict_types=1);

use App\Filament\Resources\DesignerPaymentSurchargeRateResource\Pages\CreateDesignerPaymentSurchargeRate;
use App\Filament\Resources\DesignerPaymentSurchargeRateResource\Pages\EditDesignerPaymentSurchargeRate;
use App\Filament\Resources\DesignerPaymentSurchargeRateResource\Pages\ListDesignerPaymentSurchargeRates;
use App\Models\AuditLog;
use App\Models\DesignerPaymentSurchargeRate;
use App\Models\DesignerProfile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    $this->designer = User::factory()->create();
    DesignerProfile::factory()->create(['user_id' => $this->designer->id]);

    $this->override = DesignerPaymentSurchargeRate::query()->create([
        'designer_id' => $this->designer->id,
        'nidlo_margin_bps' => 0,
        'nidlo_margin_cap_pesewas' => null,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('renders the list of designer overrides', function (): void {
    $this->actingAs($this->finance);

    Livewire\Livewire::test(ListDesignerPaymentSurchargeRates::class)
        ->assertCanSeeTableRecords([$this->override]);
});

it('creates a new override + writes an audit log', function (): void {
    $newDesigner = User::factory()->create();
    DesignerProfile::factory()->create(['user_id' => $newDesigner->id]);
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreateDesignerPaymentSurchargeRate::class)
        ->fillForm([
            'designer_id' => $newDesigner->id,
            'nidlo_margin_bps' => 100,
            'nidlo_margin_cap_pesewas' => 1500,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = DesignerPaymentSurchargeRate::query()->where('designer_id', $newDesigner->id)->first();
    expect($created)->not->toBeNull()
        ->and((int) $created->nidlo_margin_bps)->toBe(100)
        ->and((int) $created->nidlo_margin_cap_pesewas)->toBe(1500);

    $log = AuditLog::query()->where('action', 'designer_payment_surcharge_rate.created')->first();
    expect($log)->not->toBeNull();
});

it('edits an override and stores null fields when cleared (inherit from country)', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(EditDesignerPaymentSurchargeRate::class, ['record' => $this->override->id])
        ->fillForm([
            'designer_id' => $this->designer->id,
            'nidlo_margin_bps' => null,
            'nidlo_margin_cap_pesewas' => 500,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->override->refresh();
    expect($this->override->nidlo_margin_bps)->toBeNull();
    expect((int) $this->override->nidlo_margin_cap_pesewas)->toBe(500);

    $log = AuditLog::query()->where('action', 'designer_payment_surcharge_rate.updated')->first();
    expect($log)->not->toBeNull();
});

it('denies support role from mutating overrides (Policy)', function (): void {
    expect($this->support->can('create', DesignerPaymentSurchargeRate::class))->toBeFalse();
    expect($this->support->can('update', $this->override))->toBeFalse();

    expect($this->finance->can('create', DesignerPaymentSurchargeRate::class))->toBeTrue();
    expect($this->finance->can('update', $this->override))->toBeTrue();

    expect($this->admin->can('create', DesignerPaymentSurchargeRate::class))->toBeTrue();
});

it('rejects duplicate designer_id (one override per designer)', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreateDesignerPaymentSurchargeRate::class)
        ->fillForm([
            'designer_id' => $this->designer->id, // already has an override
            'nidlo_margin_bps' => 100,
        ])
        ->call('create')
        ->assertHasFormErrors(['designer_id']);
});

it('shows the inherited or overridden margin and requires a designer', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreateDesignerPaymentSurchargeRate::class)
        ->assertSee('Inherits country rate')
        ->fillForm(['nidlo_margin_bps' => 150])
        ->assertSee('= 1.50%')
        ->fillForm(['designer_id' => null])
        ->call('create')
        ->assertHasFormErrors(['designer_id' => 'required']);
});
