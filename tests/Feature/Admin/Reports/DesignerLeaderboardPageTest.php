<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Filament\Pages\Reports\DesignerLeaderboardPage;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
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

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('grants access to finance + super-admin; denies moderator', function (): void {
    $this->actingAs($this->finance);
    expect(DesignerLeaderboardPage::canAccess())->toBeTrue();

    $this->actingAs($this->moderator);
    expect(DesignerLeaderboardPage::canAccess())->toBeFalse();
});

it('counts only Delivered orders and computes on_time_rate as on_time/total', function (): void {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'display_name' => 'Top Designer',
        'rating_avg' => 4.5,
    ]);
    $client = User::factory()->client()->create();

    $deadline = now()->subDays(10);

    // Leaderboard anchors on ready_at (designer punctuality), not
    // delivered_at (client confirmation latency). 2 of 3 finished within
    // deadline + grace window -> on_time_rate = 0.6667.
    Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
        'deadline' => $deadline,
        'ready_at' => $deadline->copy()->subDay(),
        'delivered_at' => $deadline->copy()->subDay(),
    ]);
    Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
        'deadline' => $deadline,
        'ready_at' => $deadline->copy(),
        'delivered_at' => $deadline->copy(),
    ]);
    Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
        'deadline' => $deadline,
        'ready_at' => $deadline->copy()->addDays(5), // late finisher (beyond grace)
        'delivered_at' => $deadline->copy()->addDays(5),
    ]);
    // Plus a non-completed order that should be excluded entirely
    Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Sewing,
        'deadline' => $deadline,
    ]);

    $this->actingAs($this->finance);
    $rows = Livewire\Livewire::test(DesignerLeaderboardPage::class)
        ->instance()
        ->getRows();

    $hit = collect($rows)->firstWhere('designer_id', $designer->id);
    expect($hit)->not->toBeNull();
    expect($hit['orders_completed'])->toBe(3); // not 4, Sewing excluded
    expect($hit['on_time_rate'])->toBe(round(2 / 3, 4));
    expect($hit['display_name'])->toBe('Top Designer');
    expect($hit['rating_avg'])->toBe('4.50');
});

it('audit-logs report.exported when the CSV action fires', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(DesignerLeaderboardPage::class)
        ->callAction('export_csv');

    $log = AuditLog::query()->where('action', 'report.exported')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['page'])->toBe('designer_leaderboard');
    expect($log->metadata['filters'])->toHaveKeys(['from', 'until', 'country_code']);
});

it('refreshes the leaderboard as soon as the date range changes', function (): void {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'display_name' => 'Range Designer',
    ]);
    $client = User::factory()->client()->create();
    Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
        'deadline' => now()->subDays(20),
        'ready_at' => now()->subDays(20),
        'delivered_at' => now()->subDays(20),
    ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(DesignerLeaderboardPage::class)
        ->fillForm([
            'from' => now()->subDays(5)->toDateString(),
            'until' => now()->toDateString(),
        ])
        ->assertHasNoFormErrors()
        ->assertSee('No completed orders in the selected range')
        ->assertDontSee('Range Designer')
        ->fillForm(['from' => now()->subDays(30)->toDateString()])
        ->assertSee('Range Designer');
});

it('shows the required error when a date is cleared', function (): void {
    $this->actingAs($this->finance);

    Livewire\Livewire::test(DesignerLeaderboardPage::class)
        ->fillForm(['from' => null])
        ->assertHasFormErrors(['from' => 'required']);
});
