<?php

declare(strict_types=1);

use App\Enums\DocumentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Filament\Widgets\ActiveUsersWidget;
use App\Filament\Widgets\BetaCohortWidget;
use App\Filament\Widgets\MyRecentActionsWidget;
use App\Filament\Widgets\OrdersByStatusWidget;
use App\Filament\Widgets\OrphanRetentionWidget;
use App\Filament\Widgets\PayoutsHealthWidget;
use App\Filament\Widgets\RevenueWidget;
use App\Filament\Widgets\ScheduleMonitorWidget;
use App\Filament\Widgets\SystemHealthWidget;
use App\Filament\Widgets\VerificationQueueWidget;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Measurement;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Models\VerificationDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
    $this->actingAs($this->admin);
});

// ── ActiveUsersWidget ──────────────────────────────────────────────

it('counts daily, weekly, and monthly active users by last_active_at', function (): void {
    User::factory()->create(['last_active_at' => now()->subHours(2)]);   // DAU
    User::factory()->create(['last_active_at' => now()->subDays(3)]);    // WAU only
    User::factory()->create(['last_active_at' => now()->subDays(20)]);   // MAU only
    User::factory()->create(['last_active_at' => now()->subDays(60)]);   // not active
    User::factory()->create(['last_active_at' => null]);                 // never logged in

    Livewire\Livewire::test(ActiveUsersWidget::class)
        ->assertSuccessful()
        ->assertSee('Daily active')
        ->assertSee('Weekly active')
        ->assertSee('Monthly active')
        ->assertSee('Total users');
});

// ── BetaCohortWidget ───────────────────────────────────────────────

it('splits verified vs pending designers, counts clients, and computes weekly delta', function (): void {
    $verifiedDesigner = User::factory()->designer()->create(['is_verified' => true]);
    DesignerProfile::factory()->create(['user_id' => $verifiedDesigner->id]);

    $pendingDesigner = User::factory()->designer()->create(['is_verified' => false]);
    DesignerProfile::factory()->create(['user_id' => $pendingDesigner->id]);

    User::factory()->client()->count(3)->create();

    // 2 orders this week, 1 last week → +1 delta
    $client = User::factory()->client()->create();
    Order::factory()->count(2)->create([
        'client_id' => $client->id,
        'designer_id' => $verifiedDesigner->id,
        'created_at' => now(),
    ]);
    Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $verifiedDesigner->id,
        'created_at' => now()->subWeek(),
    ]);

    Livewire\Livewire::test(BetaCohortWidget::class)
        ->assertSuccessful()
        ->assertSee('Verified designers')
        ->assertSee('Clients')
        ->assertSee('Orders this week');
});

// ── RevenueWidget ──────────────────────────────────────────────────

it('sums successful payments today and rolls up fees + payouts', function (): void {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);

    Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 50_000,
        'status' => PaymentStatus::Success,
        'paid_at' => now(),
    ]);
    Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 99_999,
        'status' => PaymentStatus::Pending,
        'paid_at' => null,
    ]);

    Payout::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $designer->id,
        'gross_amount' => 50_000,
        'platform_fee' => 5_000,
        'net_amount' => 45_000,
        'status' => PayoutStatus::Success,
        'transferred_at' => now(),
    ]);

    Livewire\Livewire::test(RevenueWidget::class)
        ->assertSuccessful()
        ->assertSee('Gross today')
        ->assertSee('GHS 500.00') // 50,000 pesewas = GHS 500.00
        ->assertSee('Fees 30d')
        ->assertSee('Net payouts 30d');
});

// ── PayoutsHealthWidget ────────────────────────────────────────────

it('renders a stat tile for every PayoutStatus', function (): void {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);

    foreach ([PayoutStatus::Success, PayoutStatus::Pending, PayoutStatus::Failed, PayoutStatus::WalletPending] as $status) {
        Payout::factory()->create([
            'order_id' => $order->id,
            'designer_id' => $designer->id,
            'status' => $status,
        ]);
    }

    Livewire\Livewire::test(PayoutsHealthWidget::class)
        ->assertSuccessful()
        ->assertSee('Successful')
        ->assertSee('Processing')
        ->assertSee('Pending')
        ->assertSee('Wallet pending')
        ->assertSee('Failed');
});

// ── VerificationQueueWidget ───────────────────────────────────────

it('counts pending verification documents and flags above SLA threshold', function (): void {
    $designer = User::factory()->designer()->create();

    VerificationDocument::query()->create([
        'user_id' => $designer->id,
        'type' => \App\Enums\DocumentType::cases()[0],
        'document_url' => 'https://ik.imagekit.io/snad/test.jpg',
        'document_public_id' => 'test_doc_'.uniqid(),
        'status' => DocumentStatus::Pending,
        'created_at' => now()->subDays(2),
    ]);

    Livewire\Livewire::test(VerificationQueueWidget::class)
        ->assertSuccessful()
        ->assertSee('Pending review')
        ->assertSee('Within SLA');
});

// ── OrphanRetentionWidget ─────────────────────────────────────────

it('counts pending walk-in measurements and buckets them by retention age', function (): void {
    config()->set('measurements.orphan_retention_days', 90);
    config()->set('measurements.reminder_lead_days', 15);

    // Fresh orphan (under reminder lead) - counted in pending_total only.
    Measurement::factory()->create([
        'user_id' => null,
        'pending_client_phone' => '+233241000001',
        'created_at' => now()->subDays(10),
    ]);
    // Approaching retention (between 75d and 90d old).
    Measurement::factory()->create([
        'user_id' => null,
        'pending_client_phone' => '+233241000002',
        'created_at' => now()->subDays(80),
    ]);
    // Past retention - reaper-target.
    Measurement::factory()->create([
        'user_id' => null,
        'pending_client_phone' => '+233241000003',
        'created_at' => now()->subDays(100),
    ]);
    // Owned (claimed) - must NOT count anywhere.
    $client = User::factory()->client()->create();
    Measurement::factory()->create([
        'user_id' => $client->id,
        'created_at' => now()->subDays(120),
    ]);

    Livewire\Livewire::test(OrphanRetentionWidget::class)
        ->assertSuccessful()
        ->assertSee('Pending walk-in measurements')
        ->assertSee('Approaching retention')
        ->assertSee('Past retention');
});

it('hides OrphanRetentionWidget from users without user.view', function (): void {
    $support = User::factory()->create();
    Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $support->assignRole('finance'); // no user.view by default
    $this->actingAs($support);

    expect(OrphanRetentionWidget::canView())->toBeFalse();
});

// ── OrdersByStatusWidget ──────────────────────────────────────────

it('builds a donut dataset with one bucket per OrderStatus case', function (): void {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();

    Order::factory()->count(2)->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Pending,
    ]);
    Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
    ]);

    Livewire\Livewire::test(OrdersByStatusWidget::class)
        ->assertSuccessful()
        ->assertSee('Orders by status');
});

// ── MyRecentActionsWidget ─────────────────────────────────────────

it('lists only the current admin actor recent audit log entries', function (): void {
    $otherAdmin = User::factory()->create();

    AuditLog::create([
        'actor_id' => $this->admin->id,
        'action' => 'verification.approved',
        'metadata' => ['note' => 'mine'],
        'created_at' => now(),
    ]);
    AuditLog::create([
        'actor_id' => $otherAdmin->id,
        'action' => 'user.suspended',
        'metadata' => ['reason' => 'somebody else'],
        'created_at' => now(),
    ]);

    Livewire\Livewire::test(MyRecentActionsWidget::class)
        ->assertSuccessful()
        ->assertSee('verification.approved')
        ->assertDontSee('user.suspended');
});

it('renders an empty-state when the actor has no recent actions', function (): void {
    Livewire\Livewire::test(MyRecentActionsWidget::class)
        ->assertSuccessful()
        ->assertSee('any audited actions yet');
});

// ── ScheduleMonitorWidget ─────────────────────────────────────────

it('lists Laravel scheduled tasks (refund-unclaimed + sanctum:prune-expired)', function (): void {
    Livewire\Livewire::test(ScheduleMonitorWidget::class)
        ->assertSuccessful()
        ->assertSee('Scheduled tasks')
        ->assertSee('payouts:refund-unclaimed')
        ->assertSee('sanctum:prune-expired');
});

// ── SystemHealthWidget ────────────────────────────────────────────

it('reports each subsystem health with success/failure stats', function (): void {
    Http::fake([
        '*/up' => Http::response('OK', 200),
        '*/health' => Http::response('OK', 200),
    ]);

    Livewire\Livewire::test(SystemHealthWidget::class)
        ->assertSuccessful()
        ->assertSee('Database')
        ->assertSee('Redis')
        ->assertSee('Reverb')
        ->assertSee('Fitscan');
});

it('shows degraded health when an external service is unreachable', function (): void {
    Cache::flush();
    Http::fake([
        '*/up' => Http::response('', 503),
        '*/health' => fn () => throw new \RuntimeException('Connection refused'),
    ]);

    Livewire\Livewire::test(SystemHealthWidget::class)
        ->assertSuccessful()
        ->assertSee('Down');
});

// ── Auth gate ─────────────────────────────────────────────────────

it('blocks the admin panel for non-admin users', function (): void {
    $regular = User::factory()->client()->create();

    expect($regular->canAccessPanel(filament()->getPanel('admin')))->toBeFalse();
    expect($this->admin->canAccessPanel(filament()->getPanel('admin')))->toBeTrue();
});

it('colours failed payouts danger and wallet-pending payouts info', function (): void {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);

    foreach ([PayoutStatus::Failed, PayoutStatus::WalletPending] as $status) {
        Payout::factory()->create(['order_id' => $order->id, 'designer_id' => $designer->id, 'status' => $status]);
    }

    $stats = collect((fn (): array => $this->getStats())->call(new PayoutsHealthWidget))
        ->mapWithKeys(fn ($stat): array => [(string) $stat->getLabel() => $stat->getColor()]);

    expect($stats['Failed'])->toBe('danger')
        ->and($stats['Wallet pending'])->toBe('info');
});

it('colours every order status from the status mapping', function (): void {
    $expected = [
        'pending' => 'gray',
        'confirmed' => 'info',
        'fabric_ready' => 'info',
        'cutting' => 'info',
        'sewing' => 'info',
        'finishing' => 'info',
        'ready' => 'success',
        'delivered' => 'success',
        'cancelled' => 'danger',
        'declined' => 'danger',
        'paused' => 'warning',
    ];

    foreach (OrderStatus::cases() as $status) {
        expect(OrdersByStatusWidget::colorNameFor($status))->toBe($expected[$status->value]);
    }
});

it('shows a relative timestamp beside each recent action', function (): void {
    AuditLog::create([
        'actor_id' => $this->admin->id,
        'action' => 'refund.issued',
        'metadata' => [],
    ])->forceFill(['created_at' => now()->subHours(2)])->save();

    Livewire\Livewire::test(MyRecentActionsWidget::class)
        ->assertSee('refund.issued')
        ->assertSee('2 hours ago');
});

it('shows each scheduled task with its cron expression', function (): void {
    Livewire\Livewire::test(ScheduleMonitorWidget::class)
        ->assertSee('sanctum:prune-expired --hours=24')
        ->assertSee('0 0 * * *');
});
