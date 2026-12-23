<?php

declare(strict_types=1);

use App\Filament\Resources\MeasurementResource;
use App\Filament\Resources\MeasurementResource\Pages\EditMeasurement;
use App\Filament\Resources\MeasurementResource\Pages\ListMeasurements;
use App\Models\Measurement;
use App\Models\User;
use App\Services\Measurement\MeasurementService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super-admin', 'support', 'finance', 'moderator'] as $role) {
        Role::findOrCreate($role);
    }
    foreach (['user.view'] as $permission) {
        \Spatie\Permission\Models\Permission::findOrCreate($permission);
    }
    Role::findByName('support')->givePermissionTo('user.view');
    Role::findByName('finance')->givePermissionTo('user.view');
    Role::findByName('moderator')->givePermissionTo('user.view');
});

it('MeasurementService::claimByUserId reassigns a pending row to the target user', function () {
    $service = app(MeasurementService::class);
    $measurement = $service->createForPendingClient(
        pendingClientPhone: '+233241234567',
        label: 'Walk-in',
        unit: 'cm',
        data: [
            'upper_body' => ['bust' => 91.4, 'waist' => 72.0],
            'lower_body' => ['hips' => 100.0],
            'vertical' => ['full_height' => 170.0],
        ],
    );
    $target = User::factory()->client()->create();

    $claimed = $service->claimByUserId($target, $measurement);

    expect($claimed->user_id)->toBe($target->id);
    expect($claimed->pending_client_phone)->toBeNull();
    // First measurement on a user - should default to is_default=true,
    // mirroring the at-signup claim path.
    expect($claimed->is_default)->toBeTrue();
});

it('MeasurementService::claimByUserId refuses to operate on already-owned rows', function () {
    $existingOwner = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $existingOwner->id]);
    $newTarget = User::factory()->client()->create();

    app(MeasurementService::class)->claimByUserId($newTarget, $measurement);
})->throws(ValidationException::class, 'already belongs to a user');

it('MeasurementService::claimByUserId does NOT make the row the new default when the user already has measurements', function () {
    $target = User::factory()->client()->create();
    Measurement::factory()->create(['user_id' => $target->id, 'is_default' => true]);

    $service = app(MeasurementService::class);
    $orphan = $service->createForPendingClient(
        pendingClientPhone: '+233241234567',
        label: 'Walk-in',
        unit: 'cm',
        data: [
            'upper_body' => ['bust' => 91.4],
            'lower_body' => [],
            'vertical' => [],
        ],
    );

    $claimed = $service->claimByUserId($target, $orphan);
    expect($claimed->is_default)->toBeFalse();
});

it('MeasurementResource::forceClaim wires through MeasurementService::claimByUserId', function () {
    $service = app(MeasurementService::class);
    $orphan = $service->createForPendingClient(
        pendingClientPhone: '+233241234567',
        label: 'Walk-in',
        unit: 'cm',
        data: [
            'upper_body' => ['bust' => 91.4],
            'lower_body' => [],
            'vertical' => [],
        ],
    );
    $target = User::factory()->client()->create();

    $result = MeasurementResource::forceClaim($orphan, $target->id);

    expect($result->user_id)->toBe($target->id);
    expect($result->pending_client_phone)->toBeNull();
});

it('a matching MeasurementPolicy is registered for the new resource', function () {
    expect(class_exists(\App\Policies\MeasurementPolicy::class))->toBeTrue();
});

it('MeasurementPolicy: super-admin can update + delete', function () {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    $measurement = Measurement::factory()->create();

    $policy = new \App\Policies\MeasurementPolicy;

    expect($policy->update($admin, $measurement))->toBeTrue();
    expect($policy->delete($admin, $measurement))->toBeTrue();
    // Even super-admin can't create through the panel.
    expect($policy->create($admin))->toBeFalse();
});

it('MeasurementPolicy: support can view but cannot update or delete', function () {
    $supportAgent = User::factory()->create();
    $supportAgent->assignRole('support');
    $measurement = Measurement::factory()->create();

    $policy = new \App\Policies\MeasurementPolicy;

    expect($policy->viewAny($supportAgent))->toBeTrue();
    expect($policy->view($supportAgent, $measurement))->toBeTrue();
    expect($policy->update($supportAgent, $measurement))->toBeFalse();
    expect($policy->delete($supportAgent, $measurement))->toBeFalse();
});

it('lists a pending walk-in measurement and requires a label on edit', function () {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $orphan = app(MeasurementService::class)->createForPendingClient(
        pendingClientPhone: '+233241234567',
        label: 'Walk-in',
        unit: 'cm',
        data: [
            'upper_body' => ['bust' => 91.4],
            'lower_body' => [],
            'vertical' => [],
        ],
    );

    $this->actingAs($admin);

    Livewire\Livewire::test(ListMeasurements::class)
        ->assertCanSeeTableRecords([$orphan])
        ->assertSee('+233241234567')
        ->assertSeeHtml('fi-color-warning');

    Livewire\Livewire::test(EditMeasurement::class, ['record' => $orphan->getKey()])
        ->fillForm(['label' => null])
        ->call('save')
        ->assertHasFormErrors(['label' => 'required']);
});
