<?php

declare(strict_types=1);

use App\Filament\Pages\System\MaintenanceModePage;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\MaintenanceModeService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    $this->service = app(MaintenanceModeService::class);

    // Tests share the testing redis db; clear any leftover flag.
    Redis::del('system:maintenance_mode');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

afterEach(function (): void {
    Redis::del('system:maintenance_mode');
});

it('reports inactive when no flag has been set', function (): void {
    $status = $this->service->status();
    expect($status['active'])->toBeFalse();
    expect($status['message'])->toBeNull();
    expect($status['since'])->toBeNull();
});

it('enables maintenance mode with a custom message + audit-logs the transition', function (): void {
    $this->actingAs($this->admin);
    $this->service->enable('Brief deploy in progress.');

    $status = $this->service->status();
    expect($status['active'])->toBeTrue();
    expect($status['message'])->toBe('Brief deploy in progress.');
    expect($status['since'])->not->toBeEmpty();

    $log = AuditLog::query()->where('action', 'system.maintenance_enabled')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata['message'])->toBe('Brief deploy in progress.');
});

it('falls back to the default banner message when none is supplied', function (): void {
    $this->actingAs($this->admin);
    $this->service->enable(null);

    expect($this->service->status()['message'])->toContain('Nidlo is briefly offline');
});

it('disables maintenance mode + audit-logs the transition with previous state', function (): void {
    $this->actingAs($this->admin);
    $this->service->enable('First message');
    $this->service->disable();

    expect($this->service->isActive())->toBeFalse();

    $log = AuditLog::query()->where('action', 'system.maintenance_disabled')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['previous_message'])->toBe('First message');
});

it('public /api/system/maintenance returns the inactive shape with no-cache headers', function (): void {
    $response = $this->getJson('/api/system/maintenance');

    $response->assertSuccessful();
    $response->assertJson([
        'active' => false,
        'message' => null,
        'since' => null,
    ]);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('public /api/system/maintenance reflects the active flag', function (): void {
    $this->actingAs($this->admin);
    $this->service->enable('PWA-visible message');

    $response = $this->getJson('/api/system/maintenance');

    $response->assertSuccessful();
    $payload = $response->json();
    expect($payload['active'])->toBeTrue();
    expect($payload['message'])->toBe('PWA-visible message');
    expect($payload['since'])->not->toBeNull();
});

it('public endpoint is unauthenticated (works without a session cookie)', function (): void {
    $this->getJson('/api/system/maintenance')->assertSuccessful();
});

it('grants Filament page access to super-admin and denies support', function (): void {
    $this->actingAs($this->admin);
    expect(MaintenanceModePage::canAccess())->toBeTrue();

    $this->actingAs($this->support);
    expect(MaintenanceModePage::canAccess())->toBeFalse();
});

it('the Filament enable_maintenance action flips the flag with the supplied message', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(MaintenanceModePage::class)
        ->callAction('enable_maintenance', data: ['message' => 'Live ops note']);

    expect($this->service->isActive())->toBeTrue();
    expect($this->service->status()['message'])->toBe('Live ops note');
});

it('shows the off state, then the active warning with the banner message', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(MaintenanceModePage::class)
        ->assertSee('Maintenance mode is off')
        ->assertDontSee('Maintenance mode is active');

    $this->service->enable('Deploy note');

    Livewire\Livewire::test(MaintenanceModePage::class)
        ->assertSee('Maintenance mode is active')
        ->assertSee('Active')
        ->assertSee('Deploy note')
        ->assertDontSee('Maintenance mode is off');
});
