<?php

declare(strict_types=1);

use App\Filament\Pages\System\SmsSettingsPage;
use App\Models\AuditLog;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Sms\HubtelSmsGateway;
use App\Services\Sms\MoolreSmsGateway;
use App\Services\Sms\NullSmsGateway;
use App\Services\Sms\SmsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('grants the page to super-admin and denies it to support', function (): void {
    $this->actingAs($this->admin);
    expect(SmsSettingsPage::canAccess())->toBeTrue();

    $this->actingAs($this->support);
    expect(SmsSettingsPage::canAccess())->toBeFalse();
});

it('hydrates the form with the current setting (defaults when absent)', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(SmsSettingsPage::class)
        ->assertSet('data.primary', 'arkesel')
        ->assertSet('data.failover', 'hubtel');
});

it('saves a new primary/failover pair into system_settings and audit-logs the change', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(SmsSettingsPage::class)
        ->set('data.primary', 'moolre')
        ->set('data.failover', 'arkesel')
        ->call('save');

    expect(SystemSetting::find('sms.primary')?->value)->toBe('moolre');
    expect(SystemSetting::find('sms.failover')?->value)->toBe('arkesel');

    $log = AuditLog::query()->where('action', 'system.sms_gateways_updated')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['changed']['primary'])
        ->toEqual(['from' => 'arkesel', 'to' => 'moolre']);
    expect($log->metadata['changed']['failover'])
        ->toEqual(['from' => 'hubtel', 'to' => 'arkesel']);
});

it('allows "none" on failover and resolves a NullSmsGateway after save', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(SmsSettingsPage::class)
        ->set('data.primary', 'moolre')
        ->set('data.failover', 'none')
        ->call('save');

    expect(SystemSetting::find('sms.failover')?->value)->toBe('none');

    // Container singleton must have been dropped so the next resolve
    // picks up the new pair without a worker restart.
    $service = app(SmsService::class);

    $ref = new ReflectionObject($service);
    $primary = $ref->getProperty('primary');
    $failover = $ref->getProperty('failover');

    expect($primary->getValue($service))->toBeInstanceOf(MoolreSmsGateway::class);
    expect($failover->getValue($service))->toBeInstanceOf(NullSmsGateway::class);
});

it('refuses "none" as the primary gateway', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(SmsSettingsPage::class)
        ->set('data.primary', 'none')
        ->set('data.failover', 'hubtel')
        ->call('save');

    expect(SystemSetting::find('sms.primary'))->toBeNull();
});

it('does not audit-log a no-op save (same values resubmitted)', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(SmsSettingsPage::class)
        ->set('data.primary', 'arkesel')
        ->set('data.failover', 'hubtel')
        ->call('save');

    expect(AuditLog::query()->where('action', 'system.sms_gateways_updated')->count())->toBe(0);
});

it('refreshes the SmsService singleton after a change so live callers pick the new pair up', function (): void {
    $this->actingAs($this->admin);

    // Warm a previous instance.
    $before = app(SmsService::class);

    Livewire\Livewire::test(SmsSettingsPage::class)
        ->set('data.primary', 'hubtel')
        ->set('data.failover', 'moolre')
        ->call('save');

    $after = app(SmsService::class);

    expect($before)->not->toBe($after);

    $ref = new ReflectionObject($after);
    $primary = $ref->getProperty('primary');
    expect($primary->getValue($after))->toBeInstanceOf(HubtelSmsGateway::class);
});

it('renders the routing intro as the subheading with a single save button and no stale credentials box', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(SmsSettingsPage::class)
        ->assertSee("Pick which provider sends Nidlo's OTPs", false)
        ->assertSee('Routing')
        ->assertSee('Save gateways')
        ->assertDontSee("Each provider's keys still live in", false);
});
