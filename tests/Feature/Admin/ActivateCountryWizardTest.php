<?php

declare(strict_types=1);

use App\Filament\Resources\CountryResource\Pages\EditCountry;
use App\Models\AuditLog;
use App\Models\Country;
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

    $this->inactive = Country::query()->create([
        'name' => 'Senegal',
        'iso2' => 'SN',
        'iso3' => 'SEN',
        'phone_code' => '221',
        'region' => 'Africa',
        'subregion' => 'Western Africa',
        'is_active' => false,
        'sort_order' => 999,
    ]);

    $this->active = Country::query()->create([
        'name' => 'Ghana',
        'iso2' => 'GH',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'region' => 'Africa',
        'subregion' => 'Western Africa',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('flips is_active=true and stores prereq_checks in metadata on submit', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(EditCountry::class, ['record' => $this->inactive->getKey()])
        ->callAction('activate_country', data: [
            'payment_gateway_answer' => 'yes',
            'payment_gateway_notes' => 'Moolre confirmed live for Orange Money on 2026-05-01.',
            'sms_answer' => 'yes',
            'sms_notes' => 'Arkesel delivers to +221.',
            'legal_confirmed' => true,
            'legal_notes' => 'Compliance officer Snad confirmed ToS jurisdiction clause covers SN on 2026-05-04.',
        ]);

    $fresh = $this->inactive->fresh();
    expect($fresh->is_active)->toBeTrue();
    expect($fresh->metadata)->toHaveKey('prereq_checks');
    expect($fresh->metadata['prereq_checks']['payment_gateway']['answer'])->toBe('yes');
    expect($fresh->metadata['prereq_checks']['payment_gateway']['notes'])->toContain('Moolre');
    expect($fresh->metadata['prereq_checks']['sms']['answer'])->toBe('yes');
    expect($fresh->metadata['prereq_checks']['legal']['confirmed'])->toBeTrue();
    expect($fresh->metadata['prereq_checks']['activated_at'])->not->toBeEmpty();
    expect($fresh->metadata['prereq_checks']['activated_by'])->toBe($this->admin->id);
});

it('audit-logs country.activated_via_wizard with full prereq metadata', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(EditCountry::class, ['record' => $this->inactive->getKey()])
        ->callAction('activate_country', data: [
            'payment_gateway_answer' => 'no',
            'payment_gateway_notes' => 'Pending Moolre rollout.',
            'sms_answer' => 'yes',
            'sms_notes' => 'Hubtel covers.',
            'legal_confirmed' => true,
            'legal_notes' => 'Legal sign-off captured 2026-05-04 by compliance.',
        ]);

    $log = AuditLog::query()->where('action', 'country.activated_via_wizard')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata['iso2'])->toBe('SN');
    expect($log->metadata['prereq_checks']['payment_gateway']['answer'])->toBe('no');
    expect($log->metadata['prereq_checks']['legal']['confirmed'])->toBeTrue();
});

it('hides the activate action when the country is already active', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(EditCountry::class, ['record' => $this->active->getKey()])
        ->assertActionHidden('activate_country');
});

it('blocks non-super-admin at the Policy boundary (no EditCountry access)', function (): void {
    // CountryPolicy::update is super-admin only - support never even reaches
    // the EditCountry page, so the wizard action's visible() callback is
    // never evaluated. The role gate is the real stopper.
    expect($this->support->can('update', $this->inactive))->toBeFalse();
    expect($this->admin->can('update', $this->inactive))->toBeTrue();
});

it('preserves existing metadata keys on activation (merge, not replace)', function (): void {
    $this->inactive->update(['metadata' => ['legacy_note' => 'imported from XLent migration']]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(EditCountry::class, ['record' => $this->inactive->getKey()])
        ->callAction('activate_country', data: [
            'payment_gateway_answer' => 'yes',
            'payment_gateway_notes' => '',
            'sms_answer' => 'yes',
            'sms_notes' => '',
            'legal_confirmed' => true,
            'legal_notes' => 'Legal cleared on 2026-05-04 by compliance officer.',
        ]);

    $fresh = $this->inactive->fresh();
    expect($fresh->metadata)->toHaveKey('legacy_note');
    expect($fresh->metadata['legacy_note'])->toBe('imported from XLent migration');
    expect($fresh->metadata)->toHaveKey('prereq_checks');
});
