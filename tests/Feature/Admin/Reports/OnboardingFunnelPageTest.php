<?php

declare(strict_types=1);

use App\Enums\PaymentStatus;
use App\Filament\Pages\Reports\OnboardingFunnelPage;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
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
    expect(OnboardingFunnelPage::canAccess())->toBeTrue();

    $this->actingAs($this->admin);
    expect(OnboardingFunnelPage::canAccess())->toBeTrue();

    $this->actingAs($this->moderator);
    expect(OnboardingFunnelPage::canAccess())->toBeFalse();
});

it('buckets a 4-stage cohort into one signup-week row with the right per-stage counts', function (): void {
    // Cohort week: Monday 2 weeks ago.
    $cohortMonday = now()->subWeeks(2)->startOfWeek();

    // 5 users signed up that week.
    $users = collect(range(1, 5))->map(fn () => User::factory()->create([
        'created_at' => $cohortMonday->copy()->addHours(rand(1, 100)),
    ]));

    // 4 of them onboarded.
    $users->take(4)->each(fn (User $u) => $u->update(['onboarded_at' => now()]));

    // 3 of them placed an order (commission).
    $designerCounterparty = User::factory()->designer()->create();
    $users->take(3)->each(fn (User $u) => Order::factory()->create([
        'client_id' => $u->id,
        'designer_id' => $designerCounterparty->id,
    ]));

    // 2 of them got at least one successful payment.
    $users->take(2)->each(fn (User $u) => Payment::factory()->create([
        'payer_id' => $u->id,
        'status' => PaymentStatus::Success->value,
        'paid_at' => now(),
    ]));

    $this->actingAs($this->admin);

    $page = new OnboardingFunnelPage;
    $page->data = [
        'from' => $cohortMonday->copy()->subDays(1)->toDateString(),
        'until' => $cohortMonday->copy()->addDays(7)->toDateString(),
    ];

    $rows = $page->getRows();

    // Find the cohort week row.
    $hit = collect($rows)->first(fn ($r) => $r['cohort_week'] === $cohortMonday->toDateString());
    expect($hit)->not->toBeNull();
    expect($hit['signups'])->toBe(5);
    expect($hit['onboarded'])->toBe(4);
    expect($hit['first_commission'])->toBe(3);
    expect($hit['first_payment_success'])->toBe(2);
    expect($hit['pct_onboarded'])->toBe('80.0%');
    expect($hit['pct_first_payment'])->toBe('40.0%');
    expect($hit['dropoff_after_signup'])->toBe(1);
    expect($hit['dropoff_after_onboarding'])->toBe(1);
    expect($hit['dropoff_after_commission'])->toBe(1);
});

it('returns an empty cohort row set when no signups are in the range', function (): void {
    $this->actingAs($this->admin);
    $page = new OnboardingFunnelPage;
    $page->data = [
        'from' => now()->addYears(2)->toDateString(),
        'until' => now()->addYears(2)->addWeek()->toDateString(),
    ];

    expect($page->getRows())->toBe([]);
});

it('does not count failed or pending payments as first_payment_success', function (): void {
    $cohortMonday = now()->subWeek()->startOfWeek();
    $u = User::factory()->create(['created_at' => $cohortMonday->copy()->addHour()]);

    Payment::factory()->create([
        'payer_id' => $u->id,
        'status' => PaymentStatus::Failed->value,
        'paid_at' => null,
    ]);
    Payment::factory()->create([
        'payer_id' => $u->id,
        'status' => PaymentStatus::Pending->value,
        'paid_at' => null,
    ]);

    $this->actingAs($this->admin);
    $page = new OnboardingFunnelPage;
    $page->data = [
        'from' => $cohortMonday->copy()->subDays(1)->toDateString(),
        'until' => $cohortMonday->copy()->addDays(7)->toDateString(),
    ];

    $hit = collect($page->getRows())->first(fn ($r) => $r['cohort_week'] === $cohortMonday->toDateString());
    expect($hit['signups'])->toBe(1);
    expect($hit['first_payment_success'])->toBe(0);
});

it('audit-logs report.exported with metadata when the CSV action fires', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(OnboardingFunnelPage::class)
        ->callAction('export_csv');

    $log = AuditLog::query()->where('action', 'report.exported')->where('metadata->page', 'onboarding_funnel')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata['filters'])->toHaveKeys(['from', 'until']);
    expect($log->metadata['row_count'])->toBeInt();
});

it('excludes soft-deleted users from cohort counts', function (): void {
    $cohortMonday = now()->subWeek()->startOfWeek();
    User::factory()->create(['created_at' => $cohortMonday->copy()->addHour()]);
    $deleted = User::factory()->create(['created_at' => $cohortMonday->copy()->addHour()]);
    $deleted->delete();

    $this->actingAs($this->admin);
    $page = new OnboardingFunnelPage;
    $page->data = [
        'from' => $cohortMonday->copy()->subDays(1)->toDateString(),
        'until' => $cohortMonday->copy()->addDays(7)->toDateString(),
    ];

    $hit = collect($page->getRows())->first(fn ($r) => $r['cohort_week'] === $cohortMonday->toDateString());
    expect($hit['signups'])->toBe(1);
});

it('refreshes the cohort table as soon as the date range changes', function (): void {
    $signedUp = now()->subDays(60);
    User::factory()->create(['created_at' => $signedUp]);
    $cohortWeek = $signedUp->copy()->startOfWeek()->toDateString();

    $this->actingAs($this->finance);

    Livewire\Livewire::test(OnboardingFunnelPage::class)
        ->fillForm([
            'from' => now()->subDays(70)->toDateString(),
            'until' => now()->subDays(65)->toDateString(),
        ])
        ->assertHasNoFormErrors()
        ->assertSee('No signup cohorts in the selected range')
        ->assertDontSee($cohortWeek)
        ->fillForm(['until' => now()->subDays(50)->toDateString()])
        ->assertDontSee('No signup cohorts in the selected range')
        ->assertSee($cohortWeek);
});

it('shows the required error when a date is cleared', function (): void {
    $this->actingAs($this->finance);

    Livewire\Livewire::test(OnboardingFunnelPage::class)
        ->fillForm(['until' => null])
        ->assertHasFormErrors(['until' => 'required']);
});
