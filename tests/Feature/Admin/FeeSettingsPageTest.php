<?php

declare(strict_types=1);

use App\Filament\Pages\System\FeeSettingsPage;
use App\Filament\Pages\System\PaymentSurchargeDefaultsPage;
use App\Filament\Pages\System\PlatformCommissionDefaultsPage;
use App\Filament\Resources\DesignerPaymentSurchargeRateResource;
use App\Filament\Resources\PaymentSurchargeRateResource;
use App\Filament\Resources\PlatformFeeOverrideResource;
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
    $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $finance->syncPermissions(['payout.retry', 'user.view']);
    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view']);

    $this->finance = User::factory()->create();
    $this->finance->assignRole('finance');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('grants access to finance and denies support', function (): void {
    $this->actingAs($this->finance);
    expect(FeeSettingsPage::canAccess())->toBeTrue();

    $this->actingAs($this->support);
    expect(FeeSettingsPage::canAccess())->toBeFalse();
});

it('renders a card linking to each fee setting', function (): void {
    $this->actingAs($this->finance);

    Livewire\Livewire::test(FeeSettingsPage::class)
        ->assertSuccessful()
        ->assertSee('Service fees (defaults)')
        ->assertSee('Service fees (country)')
        ->assertSee('Service fees (designer overrides)')
        ->assertSee('Platform commission (defaults)')
        ->assertSee('Commission overrides')
        ->assertSee(PaymentSurchargeDefaultsPage::getUrl())
        ->assertSee(PaymentSurchargeRateResource::getUrl('index'))
        ->assertSee(DesignerPaymentSurchargeRateResource::getUrl('index'))
        ->assertSee(PlatformCommissionDefaultsPage::getUrl())
        ->assertSee(PlatformFeeOverrideResource::getUrl('index'));
});
