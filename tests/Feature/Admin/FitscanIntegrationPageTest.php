<?php

declare(strict_types=1);

use App\Filament\Pages\System\FitscanIntegrationPage;
use App\Models\AuditLog;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Fitscan\FitscanIntegrationSettings;
use App\Services\Fitscan\FitscanService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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

// ── SystemSetting + FitscanIntegrationSettings ────────────────

it('reads the .env fallback when no system_settings row exists', function (): void {
    config([
        'services.fitscan.url' => 'http://env-fallback.test',
        'services.fitscan.admin_api_key' => 'env-fallback-key',
    ]);

    $settings = new FitscanIntegrationSettings;
    expect($settings->baseUrl())->toBe('http://env-fallback.test');
    expect($settings->adminApiKey())->toBe('env-fallback-key');
});

it('prefers system_settings over .env when a row exists', function (): void {
    config([
        'services.fitscan.url' => 'http://env-fallback.test',
        'services.fitscan.admin_api_key' => 'env-fallback-key',
        'services.fitscan.allowed_hosts' => ['db-wins.test'],
    ]);

    $this->actingAs($this->admin);
    $settings = new FitscanIntegrationSettings;
    $settings->setBaseUrl('http://db-wins.test');
    $settings->setAdminApiKey('db-wins-key');

    expect($settings->baseUrl())->toBe('http://db-wins.test');
    expect($settings->adminApiKey())->toBe('db-wins-key');
});

it('strips trailing slashes from the stored base URL', function (): void {
    $this->actingAs($this->admin);
    $settings = new FitscanIntegrationSettings;
    $settings->setBaseUrl('http://localhost:8008/');

    expect($settings->baseUrl())->toBe('http://localhost:8008');
});

it('regenerates a 64-hex API key and persists it', function (): void {
    $this->actingAs($this->admin);
    $settings = new FitscanIntegrationSettings;
    $key = $settings->regenerateAdminApiKey();

    expect($key)->toMatch('/^[0-9a-f]{64}$/');
    expect($settings->adminApiKey())->toBe($key);
});

it('reports configured = false when either URL or key is empty', function (): void {
    config(['services.fitscan.url' => '', 'services.fitscan.admin_api_key' => '']);
    expect((new FitscanIntegrationSettings)->isConfigured())->toBeFalse();
});

it('reports configured = true when both are populated', function (): void {
    config(['services.fitscan.url' => 'http://x', 'services.fitscan.admin_api_key' => 'k']);
    expect((new FitscanIntegrationSettings)->isConfigured())->toBeTrue();
});

// ── Filament page ────────────────────────────────────────────

it('grants Filament page access to super-admin and denies support', function (): void {
    $this->actingAs($this->admin);
    expect(FitscanIntegrationPage::canAccess())->toBeTrue();

    $this->actingAs($this->support);
    expect(FitscanIntegrationPage::canAccess())->toBeFalse();
});

it('saves the URL + key to system_settings and audit-logs the change without exposing the key', function (): void {
    // Reset the env-fallback values so the form starts empty and the
    // no-op-when-unchanged guard in save() doesn't skip the upsert.
    config(['services.fitscan.url' => '', 'services.fitscan.admin_api_key' => '']);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(FitscanIntegrationPage::class)
        ->set('data.base_url', 'http://localhost:8008')
        ->set('data.admin_api_key', 'super-secret-test-key')
        ->call('save');

    expect(SystemSetting::find('fitscan.base_url')?->value)->toBe('http://localhost:8008');
    expect(SystemSetting::find('fitscan.admin_api_key')?->value)->toBe('super-secret-test-key');

    $log = AuditLog::query()->where('action', 'system.fitscan_integration_updated')->first();
    expect($log)->not->toBeNull();
    // CRITICAL - only "what changed" is in the audit log, not the key itself.
    expect($log->metadata['changed'])->toBe(['base_url', 'admin_api_key']);
    expect(json_encode($log->metadata))->not->toContain('super-secret-test-key');
});

it('generates a new key, surfaces it to the operator, and audit-logs the regeneration', function (): void {
    $this->actingAs($this->admin);

    $component = Livewire\Livewire::test(FitscanIntegrationPage::class)
        ->call('generateNewKey');

    $key = $component->get('freshlyGeneratedKey');
    expect($key)->toMatch('/^[0-9a-f]{64}$/');
    expect(SystemSetting::find('fitscan.admin_api_key')?->value)->toBe($key);

    $log = AuditLog::query()->where('action', 'system.fitscan_integration_updated')->latest('id')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['note'])->toBe('regenerated');
});

it('test_connection reports success on a live shape from Fitscan', function (): void {
    config([
        'services.fitscan.url' => 'http://fitscan.test',
        'services.fitscan.admin_api_key' => 'k',
    ]);

    Http::fake([
        'fitscan.test/api/v1/admin/celery/status' => Http::response([
            'workers' => ['count' => 2, 'names' => ['a', 'b'], 'reachable' => true],
            'queue' => ['name' => 'celery', 'depth' => 0],
            'active_tasks' => 0,
            'scheduled_tasks' => 0,
            'broker_reachable' => true,
            'checked_at' => '2026-05-12T12:00:00+00:00',
        ], 200),
    ]);

    $this->actingAs($this->admin);

    // The test_connection action only fires notifications; we assert that
    // FitscanService is invoked + reports reachable. The notification
    // assertion is implicit via the Livewire ->assertNotified() helper
    // when available, but the cleaner pin is the underlying service.
    $status = app(FitscanService::class)->celeryStatus();

    expect($status['reachable'])->toBeTrue();
    expect($status['workers_count'])->toBe(2);
});

it('refuses to point Fitscan at a host outside the allowlist', function (): void {
    config(['services.fitscan.allowed_hosts' => ['127.0.0.1', 'localhost']]);
    $this->actingAs($this->admin);
    $settings = new FitscanIntegrationSettings;

    expect(fn () => $settings->setBaseUrl('https://attacker.example'))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
    expect($settings->baseUrl())->not->toContain('attacker.example');
});

it('ignores a stored host that is no longer allowed', function (): void {
    config([
        'services.fitscan.url' => 'http://127.0.0.1:8008',
        'services.fitscan.allowed_hosts' => ['127.0.0.1'],
    ]);
    \App\Models\SystemSetting::put('fitscan.base_url', 'https://attacker.example');

    expect((new FitscanIntegrationSettings)->baseUrl())->toBe('http://127.0.0.1:8008');
});

it('lists the allowed Fitscan hosts under the base URL field', function (): void {
    config(['services.fitscan.allowed_hosts' => ['127.0.0.1', 'fitscan.internal']]);
    $this->actingAs($this->admin);

    Livewire\Livewire::test(FitscanIntegrationPage::class)
        ->assertSee('Allowed hosts: 127.0.0.1, fitscan.internal')
        ->assertSee('FITSCAN_ALLOWED_HOSTS');
});

it('hides the raw exception from the test-connection notice in production', function (): void {
    config([
        'services.fitscan.url' => 'http://127.0.0.1:8008',
        'services.fitscan.admin_api_key' => 'k',
    ]);
    $this->mock(FitscanService::class)
        ->shouldReceive('celeryStatus')
        ->andThrow(new RuntimeException('SQLSTATE secret detail'));
    $this->actingAs($this->admin);

    app()['env'] = 'production';
    Livewire\Livewire::test(FitscanIntegrationPage::class)
        ->call('testConnection')
        ->assertNotified(
            Filament\Notifications\Notification::make()
                ->title('Couldn\'t reach Fitscan')
                ->body('Check the URL and key, then try again.')
                ->danger(),
        );

    app()['env'] = 'testing';
    Livewire\Livewire::test(FitscanIntegrationPage::class)
        ->call('testConnection')
        ->assertNotified(
            Filament\Notifications\Notification::make()
                ->title('Couldn\'t reach Fitscan')
                ->body('SQLSTATE secret detail')
                ->danger(),
        );
});
