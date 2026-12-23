<?php

declare(strict_types=1);

use App\Filament\Pages\Reports\GeographicDistributionPage;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\Order;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view', 'payment.view'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $finance->syncPermissions(['payment.view']);
    $moderator = Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
    $moderator->syncPermissions(['user.view']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->finance = User::factory()->create();
    $this->finance->assignRole('finance');

    $this->moderator = User::factory()->create();
    $this->moderator->assignRole('moderator');

    Country::query()->create([
        'name' => 'Ghana', 'iso2' => 'GH', 'iso3' => 'GHA',
        'phone_code' => '233', 'is_active' => true, 'sort_order' => 1,
    ]);
    Country::query()->create([
        'name' => 'Nigeria', 'iso2' => 'NG', 'iso3' => 'NGA',
        'phone_code' => '234', 'is_active' => true, 'sort_order' => 2,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('grants access to finance + super-admin; denies moderator', function (): void {
    $this->actingAs($this->finance);
    expect(GeographicDistributionPage::canAccess())->toBeTrue();

    $this->actingAs($this->admin);
    expect(GeographicDistributionPage::canAccess())->toBeTrue();

    $this->actingAs($this->moderator);
    expect(GeographicDistributionPage::canAccess())->toBeFalse();
});

it('ranks countries by order count and resolves country_name from the lookup table', function (): void {
    $designer = User::factory()->designer()->create();

    // 3 orders from Ghana clients, 1 order from Nigeria, 1 from a US-coded
    // client (no Country row → falls back to the bare iso2 code).
    foreach (['GH', 'GH', 'GH', 'NG', 'US'] as $iso) {
        $client = User::factory()->client()->create(['country_code' => $iso, 'city' => 'X']);
        Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);
    }

    $this->actingAs($this->admin);
    $page = new GeographicDistributionPage;
    $page->data = [
        'from' => now()->subDay()->toDateString(),
        'until' => now()->addDay()->toDateString(),
    ];

    $rows = $page->getCountryRows();

    // First row should be GH with 3 orders.
    expect($rows[0]['country_code'])->toBe('GH');
    expect($rows[0]['country_name'])->toBe('Ghana');
    expect($rows[0]['order_count'])->toBe(3);
    expect($rows[0]['distinct_clients'])->toBe(3);
    expect($rows[0]['pct_of_total'])->toBe('60.0%');

    // US should appear without a Country row - name falls back to the iso2.
    $us = collect($rows)->first(fn ($r) => $r['country_code'] === 'US');
    expect($us['country_name'])->toBe('US');
});

it('ranks cities by order count, top 20 only', function (): void {
    $designer = User::factory()->designer()->create();
    foreach (['Accra', 'Accra', 'Accra', 'Kumasi'] as $city) {
        $client = User::factory()->client()->create(['country_code' => 'GH', 'city' => $city]);
        Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);
    }

    $this->actingAs($this->admin);
    $page = new GeographicDistributionPage;
    $page->data = [
        'from' => now()->subDay()->toDateString(),
        'until' => now()->addDay()->toDateString(),
    ];

    $rows = $page->getCityRows();

    expect($rows[0]['city'])->toBe('Accra');
    expect($rows[0]['order_count'])->toBe(3);
    expect($rows[0]['pct_of_total'])->toBe('75.0%');
    expect(collect($rows)->pluck('city')->all())->toContain('Kumasi');
});

it('returns empty arrays when no orders fall in the date range', function (): void {
    $this->actingAs($this->admin);
    $page = new GeographicDistributionPage;
    $page->data = [
        'from' => now()->addYears(2)->toDateString(),
        'until' => now()->addYears(2)->addWeek()->toDateString(),
    ];

    expect($page->getCountryRows())->toBe([]);
    expect($page->getCityRows())->toBe([]);
});

it('audit-logs report.exported with metadata when the CSV action fires', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(GeographicDistributionPage::class)
        ->callAction('export_csv');

    $log = AuditLog::query()
        ->where('action', 'report.exported')
        ->where('metadata->page', 'geographic_distribution')
        ->first();

    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata['filters'])->toHaveKeys(['from', 'until']);
    expect($log->metadata)->toHaveKeys(['country_rows', 'city_rows']);
});

it('excludes orders from clients with empty/null city in city ranking', function (): void {
    $designer = User::factory()->designer()->create();
    $clientNoCity = User::factory()->client()->create(['country_code' => 'GH', 'city' => '']);
    $clientWithCity = User::factory()->client()->create(['country_code' => 'GH', 'city' => 'Accra']);
    Order::factory()->create(['client_id' => $clientNoCity->id, 'designer_id' => $designer->id]);
    Order::factory()->create(['client_id' => $clientWithCity->id, 'designer_id' => $designer->id]);

    $this->actingAs($this->admin);
    $page = new GeographicDistributionPage;
    $page->data = [
        'from' => now()->subDay()->toDateString(),
        'until' => now()->addDay()->toDateString(),
    ];

    $rows = $page->getCityRows();
    // Only the Accra row appears; the empty-city order is filtered out.
    expect(collect($rows)->pluck('city')->all())->toBe(['Accra']);
    expect($rows[0]['order_count'])->toBe(1);
});

it('refreshes both rankings as soon as the date range changes', function (): void {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create(['country_code' => 'GH', 'city' => 'Tamale']);
    Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'created_at' => now()->subDays(20),
    ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(GeographicDistributionPage::class)
        ->fillForm([
            'from' => now()->subDays(5)->toDateString(),
            'until' => now()->toDateString(),
        ])
        ->assertHasNoFormErrors()
        ->assertSee('No orders in the selected range')
        ->assertSee('No cities with orders in the selected range')
        ->assertDontSee('Tamale')
        ->fillForm(['from' => now()->subDays(30)->toDateString()])
        ->assertSee('Ghana')
        ->assertSee('Tamale');
});

it('shows the required error when a date is cleared', function (): void {
    $this->actingAs($this->finance);

    Livewire\Livewire::test(GeographicDistributionPage::class)
        ->fillForm(['until' => null])
        ->assertHasFormErrors(['until' => 'required']);
});
