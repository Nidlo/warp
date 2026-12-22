<?php

declare(strict_types=1);

use App\Enums\PaymentStatus;
use App\Filament\Pages\Reports\DailyRevenuePage;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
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
    expect(DailyRevenuePage::canAccess())->toBeTrue();

    $this->actingAs($this->admin);
    expect(DailyRevenuePage::canAccess())->toBeTrue();

    $this->actingAs($this->moderator);
    expect(DailyRevenuePage::canAccess())->toBeFalse();
});

it('aggregates a seeded payment + payout + refund into the right per-day row', function (): void {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    // Fix the day to 5 days ago
    $day = now()->subDays(5)->startOfDay();

    $successPayment = Payment::factory()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 50_000,
        'paid_at' => $day,
    ]);
    Payout::factory()->success()->create([
        'payment_id' => $successPayment->id,
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'gross_amount' => 50_000,
        'platform_fee' => 5_000,
        'net_amount' => 45_000,
        'transferred_at' => $day,
    ]);

    // A separate payment that refunded on the same day
    $refundedPayment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 8_000,
        'status' => PaymentStatus::Refunded->value,
        'refunded_at' => $day,
    ]);

    $this->actingAs($this->finance);
    $component = Livewire\Livewire::test(DailyRevenuePage::class);
    $rows = $component->instance()->getRows();

    $hit = collect($rows)->firstWhere('date', $day->toDateString());

    expect($hit)->not->toBeNull();
    expect($hit['gross_pesewas'])->toBe(50_000);
    expect($hit['orders'])->toBe(1);
    expect($hit['fees_pesewas'])->toBe(5_000);
    expect($hit['net_pesewas'])->toBe(45_000);
    expect($hit['refunds_pesewas'])->toBe(8_000);
});

it('audit-logs report.exported with metadata when the CSV action fires', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(DailyRevenuePage::class)
        ->callAction('export_csv');

    $log = AuditLog::query()->where('action', 'report.exported')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata['page'])->toBe('daily_revenue');
    expect($log->metadata['filters'])->toHaveKeys(['from', 'until']);
    expect($log->metadata['row_count'])->toBeInt();
});

it('refreshes the daily rows as soon as the date range changes', function (): void {
    $this->actingAs($this->finance);

    $from = now()->subDays(3)->toDateString();
    $until = now()->subDays(2)->toDateString();
    $outside = now()->subDays(10)->toDateString();

    $component = Livewire\Livewire::test(DailyRevenuePage::class)
        ->fillForm(['from' => $from, 'until' => $until])
        ->assertHasNoFormErrors()
        ->assertSee($from)
        ->assertSee($until)
        ->assertDontSee($outside);

    expect($component->instance()->getRows())->toHaveCount(2);
});

it('shows the required error when a date is cleared', function (): void {
    $this->actingAs($this->finance);

    Livewire\Livewire::test(DailyRevenuePage::class)
        ->fillForm(['from' => null])
        ->assertHasFormErrors(['from' => 'required']);
});
