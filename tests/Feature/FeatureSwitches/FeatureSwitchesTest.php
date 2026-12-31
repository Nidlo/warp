<?php

declare(strict_types=1);

use App\Enums\FeatureKey;
use App\Filament\Pages\System\FeatureSwitchesPage;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Services\FeatureSwitches;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->switches = app(FeatureSwitches::class);
    $this->user = User::factory()->create();
    $this->other = User::factory()->create();
    $this->atelier = Organization::create(['name' => 'Kente House', 'owner_id' => $this->user->id]);
    $this->otherAtelier = Organization::create(['name' => 'Batik Lane', 'owner_id' => $this->other->id]);
});

it('keeps every feature off until an admin turns it on', function (): void {
    foreach (FeatureKey::cases() as $feature) {
        expect($this->switches->isOn($feature, $this->user, $this->atelier))->toBeFalse();
    }
});

it('turns a feature on for everyone', function (): void {
    $this->switches->update(FeatureKey::Ateliers, true);

    expect($this->switches->isOn(FeatureKey::Ateliers))->toBeTrue()
        ->and($this->switches->isOn(FeatureKey::Ateliers, $this->other))->toBeTrue()
        ->and($this->switches->isOn(FeatureKey::TeamThread, $this->other))->toBeFalse();
});

it('turns a feature on for one user only', function (): void {
    $this->switches->update(FeatureKey::Ateliers, false, [$this->user->id]);

    expect($this->switches->isOn(FeatureKey::Ateliers, $this->user))->toBeTrue()
        ->and($this->switches->isOn(FeatureKey::Ateliers, $this->other))->toBeFalse()
        ->and($this->switches->isOn(FeatureKey::Ateliers))->toBeFalse();
});

it('turns a feature on for one atelier only', function (): void {
    $this->switches->update(FeatureKey::TeamProduction, false, [], [$this->atelier->id]);

    expect($this->switches->isOn(FeatureKey::TeamProduction, $this->other, $this->atelier))->toBeTrue()
        ->and($this->switches->isOn(FeatureKey::TeamProduction, $this->other, $this->otherAtelier))->toBeFalse()
        ->and($this->switches->isOn(FeatureKey::TeamProduction, $this->user))->toBeFalse();
});

describe('admin page', function (): void {
    beforeEach(function (): void {
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('super-admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    });

    it('is open to super-admins only', function (): void {
        $support = User::factory()->create();
        $support->assignRole('support');

        $this->actingAs($support);
        expect(FeatureSwitchesPage::canAccess())->toBeFalse();

        $this->actingAs($this->admin);
        expect(FeatureSwitchesPage::canAccess())->toBeTrue();
    });

    it('lists every feature', function (): void {
        $this->actingAs($this->admin);

        $page = Livewire::test(FeatureSwitchesPage::class)->assertOk();
        foreach (FeatureKey::cases() as $feature) {
            $page->assertSee($feature->label());
        }
    });

    it('records the admin as actor when only the admin guard is signed in', function (): void {
        $this->actingAs($this->admin);
        $page = Livewire::test(FeatureSwitchesPage::class);

        Auth::guard('web')->forgetUser();
        Auth::guard('admin')->setUser($this->admin);

        $page->set('data.ateliers.everyone', true)
            ->call('save')
            ->assertHasNoErrors();

        expect(AuditLog::query()->where('action', 'system.feature_switches_updated')->sole()->actor_id)
            ->toBe($this->admin->id);
    });

    it('leaves every switch unchanged when the audit log cannot be written', function (): void {
        $this->actingAs($this->admin);
        AuditLog::creating(fn (): never => throw new RuntimeException('audit store down'));

        expect(fn () => Livewire::test(FeatureSwitchesPage::class)
            ->set('data.ateliers.everyone', true)
            ->call('save'))->toThrow(RuntimeException::class);

        expect($this->switches->isOn(FeatureKey::Ateliers))->toBeFalse();
    });

    it('saves a switch for one atelier and audit-logs the change', function (): void {
        $this->actingAs($this->admin);

        Livewire::test(FeatureSwitchesPage::class)
            ->set('data.ateliers.organizations', [$this->atelier->id])
            ->call('save')
            ->assertHasNoErrors();

        expect($this->switches->isOn(FeatureKey::Ateliers, null, $this->atelier))->toBeTrue()
            ->and($this->switches->isOn(FeatureKey::Ateliers, null, $this->otherAtelier))->toBeFalse();

        $log = AuditLog::query()->where('action', 'system.feature_switches_updated')->sole();
        expect($log->actor_id)->toBe($this->admin->id)
            ->and($log->metadata['changes'])->toHaveKey('ateliers')
            ->and($log->metadata['changes'])->not->toHaveKey('team_thread');
    });
});
