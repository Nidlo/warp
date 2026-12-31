<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\PayoutStatus;
use App\Filament\Resources\PaymentResource\Pages\ListPayments;
use App\Filament\Resources\PayoutResource\Pages\ListPayouts;
use App\GraphQL\Directives\FeatureDirective;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\DesignerProfile;
use App\Models\ExternalPayment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrganizationMember;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Services\Atelier\AtelierFinanceService;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

const FINANCE_TOTALS = 'query ($atelierId: ID!, $from: Date!, $to: Date!) { atelierFinance(atelierId: $atelierId, from: $from, to: $to) { list count totalPesewas } }';

const FINANCE_ENTRIES = 'query ($atelierId: ID!, $from: Date!, $to: Date!, $list: AtelierFinanceList!, $page: Int! = 1) { atelierFinanceEntries(atelierId: $atelierId, from: $from, to: $to, list: $list, page: $page) { hasMore entries { id orderId orderReference label amountPesewas feePesewas status date } } }';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-06-30 12:00:00'));
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::AtelierFinance, true);

    $this->owner = financeDesigner();
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->order = financeOrder($this, $this->atelier->id);
    $this->payer = User::factory()->client()->create();
});

function financeDesigner(): User
{
    $user = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $user->id]);

    return $user->refresh();
}

function financeMember(object $test, DefaultAtelierRole $role): User
{
    $user = financeDesigner();
    OrganizationMember::create([
        'organization_id' => $test->atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $test->atelier->defaultRole($role)->id,
        'joined_at' => now(),
    ]);

    return $user;
}

function financeOrder(object $test, ?string $atelierId): Order
{
    return Order::factory()->create([
        'designer_id' => $test->owner->id,
        'organization_id' => $atelierId,
        'status' => 'confirmed',
        'blueprint' => ['garment_type' => 'wedding_dress'],
    ]);
}

/** @param  array<string, mixed>  $attributes */
function financePayment(object $test, int $amount, string $paidAt, array $attributes = []): Payment
{
    return Payment::factory()->success()->create([
        'order_id' => $test->order->id,
        'payer_id' => $test->payer->id,
        'amount' => $amount,
        'paid_at' => $paidAt,
        ...$attributes,
    ]);
}

/** @param  array<string, mixed>  $attributes */
function financePayout(object $test, int $net, array $attributes = []): Payout
{
    $order = $attributes['order_id'] ?? $test->order->id;

    return Payout::factory()->create([
        'payment_id' => Payment::factory()->failed()->create(['order_id' => $order, 'payer_id' => $test->payer->id])->id,
        'designer_id' => $test->owner->id,
        'order_id' => $order,
        'gross_amount' => $net + 500,
        'platform_fee' => 500,
        'net_amount' => $net,
        ...$attributes,
    ]);
}

/** @param  array<string, mixed>  $variables */
function financeGql(object $test, User $viewer, string $query, array $variables = []): TestResponse
{
    app('auth')->forgetGuards();

    return $test->actingAs($viewer, 'web')
        ->withHeaders(['Referer' => 'http://localhost:3000/', 'Origin' => 'http://localhost:3000'])
        ->postJson('/graphql', ['query' => $query, 'variables' => [
            'atelierId' => $test->atelier->id, 'from' => '2026-06-01', 'to' => '2026-06-30', ...$variables,
        ]]);
}

/** @return array{list: string, count: int, totalPesewas: int} */
function financeTotal(object $test, string $list): array
{
    return collect(financeGql($test, $test->owner, FINANCE_TOTALS)->assertJsonMissingPath('errors')->json('data.atelierFinance'))
        ->firstWhere('list', $list);
}

/** @return list<array<string, mixed>> */
function financeEntries(object $test, string $list): array
{
    return financeGql($test, $test->owner, FINANCE_ENTRIES, ['list' => $list])
        ->assertJsonMissingPath('errors')
        ->json('data.atelierFinanceEntries.entries');
}

it('answers with every total, at zero, when nothing moved', function (): void {
    expect(financeGql($this, $this->owner, FINANCE_TOTALS)->json('data.atelierFinance'))->toBe([
        ['list' => 'PAYMENTS', 'count' => 0, 'totalPesewas' => 0],
        ['list' => 'OFFLINE', 'count' => 0, 'totalPesewas' => 0],
        ['list' => 'REFUNDS', 'count' => 0, 'totalPesewas' => 0],
        ['list' => 'PAID_OUT', 'count' => 0, 'totalPesewas' => 0],
        ['list' => 'PAYOUTS_WAITING', 'count' => 0, 'totalPesewas' => 0],
        ['list' => 'COSTS', 'count' => 0, 'totalPesewas' => 0],
    ]);
});

it('counts payments received on both edge days, on this atelier only', function (): void {
    financePayment($this, 10_000, '2026-06-01 00:00:00');
    $last = financePayment($this, 5_000, '2026-06-30 23:59:59');
    financePayment($this, 1_000, '2026-05-31 23:59:59');
    financePayment($this, 1_000, '2026-07-01 00:00:00');
    Payment::factory()->create(['order_id' => $this->order->id, 'payer_id' => $this->payer->id]);
    Payment::factory()->failed()->create(['order_id' => $this->order->id, 'payer_id' => $this->payer->id]);
    $other = app(AtelierService::class)->create(financeDesigner(), ['name' => 'Other House']);
    financePayment($this, 1_000, '2026-06-10', ['order_id' => financeOrder($this, null)->id]);
    financePayment($this, 1_000, '2026-06-10', ['order_id' => financeOrder($this, $other->id)->id]);

    expect(financeTotal($this, 'PAYMENTS'))->toMatchArray(['count' => 2, 'totalPesewas' => 15_000]);

    $entries = financeEntries($this, 'PAYMENTS');
    expect($entries)->toHaveCount(2)
        ->and($entries[0])->toMatchArray([
            'id' => $last->id,
            'orderId' => $this->order->id,
            'orderReference' => $this->order->displayReference(),
            'label' => 'Wedding dress',
            'amountPesewas' => 5_000,
            'feePesewas' => null,
            'status' => null,
        ]);
});

it('keeps the money of a deleted order', function (): void {
    financePayment($this, 10_000, '2026-06-10');
    $this->order->delete();

    expect(financeTotal($this, 'PAYMENTS')['totalPesewas'])->toBe(10_000)
        ->and(financeEntries($this, 'PAYMENTS')[0]['orderReference'])->toBe($this->order->displayReference());
});

it('counts a refunded payment in full when paid, and what was returned when refunded', function (?int $returned, int $counted): void {
    financePayment($this, 10_000, '2026-06-05', [
        'status' => 'refunded',
        'total_charged_pesewas' => 10_200,
        'refunded_at' => '2026-06-20',
        'metadata' => $returned === null ? null : ['refunded_amount_pesewas' => $returned],
    ]);
    financePayment($this, 3_000, '2026-06-06', ['status' => 'refunded', 'refunded_at' => '2026-07-02']);

    expect(financeTotal($this, 'PAYMENTS')['totalPesewas'])->toBe(13_000)
        ->and(financeTotal($this, 'REFUNDS'))->toMatchArray(['count' => 1, 'totalPesewas' => $counted])
        ->and(financeEntries($this, 'REFUNDS')[0]['amountPesewas'])->toBe($counted)
        ->and(collect(financeEntries($this, 'PAYMENTS'))->pluck('amountPesewas')->all())->toBe([3_000, 10_000]);
})->with([
    'part of it' => [4_000, 4_000],
    'all of it with the surcharge' => [10_200, 10_000],
    'before amounts were recorded' => [null, 10_000],
]);

it('counts confirmed offline payments only', function (): void {
    ExternalPayment::factory()->confirmed()->create(['order_id' => $this->order->id, 'amount' => 7_000, 'paid_at' => '2026-06-30']);
    ExternalPayment::factory()->create(['order_id' => $this->order->id, 'paid_at' => '2026-06-10']);
    ExternalPayment::factory()->rejected()->create(['order_id' => $this->order->id, 'paid_at' => '2026-06-10']);

    expect(financeTotal($this, 'OFFLINE'))->toMatchArray(['count' => 1, 'totalPesewas' => 7_000])
        ->and(financeEntries($this, 'OFFLINE')[0]['amountPesewas'])->toBe(7_000);
});

it('separates payouts that arrived from those on the way', function (): void {
    financePayout($this, 9_000, ['status' => PayoutStatus::Success, 'transferred_at' => '2026-06-30 20:00', 'created_at' => '2026-05-01']);
    financePayout($this, 8_000, ['status' => PayoutStatus::Success, 'transferred_at' => '2026-05-30', 'created_at' => '2026-05-30']);
    foreach ([PayoutStatus::Pending, PayoutStatus::Processing, PayoutStatus::WalletPending, PayoutStatus::Failed, PayoutStatus::Refunded] as $status) {
        financePayout($this, 1_000, ['status' => $status, 'created_at' => '2026-06-15']);
    }

    expect(financeTotal($this, 'PAID_OUT'))->toMatchArray(['count' => 1, 'totalPesewas' => 9_000])
        ->and(financeEntries($this, 'PAID_OUT')[0])->toMatchArray(['amountPesewas' => 9_000, 'feePesewas' => 500, 'status' => null])
        ->and(financeTotal($this, 'PAYOUTS_WAITING'))->toMatchArray(['count' => 4, 'totalPesewas' => 4_000])
        ->and(collect(financeEntries($this, 'PAYOUTS_WAITING'))->pluck('status')->sort()->values()->all())
        ->toBe(['failed', 'pending', 'processing', 'wallet_pending']);
});

it('counts purchased cost-book items, price times quantity', function (): void {
    OrderItem::factory()->purchased()->create(['order_id' => $this->order->id, 'name' => 'Lace trim', 'unit_cost' => 1_250, 'quantity' => 3, 'created_at' => '2026-06-10']);
    OrderItem::factory()->create(['order_id' => $this->order->id, 'created_at' => '2026-06-10']);
    OrderItem::factory()->purchased()->create(['order_id' => $this->order->id, 'created_at' => '2026-05-10']);

    expect(financeTotal($this, 'COSTS'))->toMatchArray(['count' => 1, 'totalPesewas' => 3_750])
        ->and(financeEntries($this, 'COSTS')[0])->toMatchArray(['label' => 'Lace trim', 'amountPesewas' => 3_750]);
});

it('opens to admins and finance, and refuses other members', function (DefaultAtelierRole $role, bool $allowed): void {
    $member = financeMember($this, $role);

    foreach ([FINANCE_TOTALS => [], FINANCE_ENTRIES => ['list' => 'PAYMENTS']] as $query => $variables) {
        $response = financeGql($this, $member, $query, $variables);
        $allowed
            ? $response->assertJsonMissingPath('errors')
            : $response->assertJsonPath('errors.0.message', AtelierFinanceService::NO_ACCESS)->assertJsonPath('data', null);
    }
})->with([
    'admin' => [DefaultAtelierRole::Admin, true],
    'finance' => [DefaultAtelierRole::Finance, true],
    'PA' => [DefaultAtelierRole::Pa, false],
    'designer' => [DefaultAtelierRole::Designer, false],
]);

it('refuses someone outside the atelier without confirming it exists', function (): void {
    $outsider = financeDesigner();

    financeGql($this, $outsider, FINANCE_TOTALS)->assertJsonPath('errors.0.message', ResolveActiveContext::NO_ACCESS);
    financeGql($this, $outsider, FINANCE_ENTRIES, ['list' => 'COSTS'])->assertJsonPath('errors.0.message', ResolveActiveContext::NO_ACCESS);
});

it('stays closed while the switch is off', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::AtelierFinance, false);

    financeGql($this, $this->owner, FINANCE_TOTALS)->assertJsonPath('errors.0.message', FeatureDirective::UNAVAILABLE);
    financeGql($this, $this->owner, FINANCE_ENTRIES, ['list' => 'COSTS'])->assertJsonPath('errors.0.message', FeatureDirective::UNAVAILABLE);
});

it('refuses backwards ranges and ranges over a year', function (string $from, string $to): void {
    financeGql($this, $this->owner, FINANCE_TOTALS, ['from' => $from, 'to' => $to])
        ->assertJsonPath('errors.0.message', AtelierFinanceService::BAD_RANGE);
    financeGql($this, $this->owner, FINANCE_ENTRIES, ['from' => $from, 'to' => $to, 'list' => 'COSTS'])
        ->assertJsonPath('errors.0.message', AtelierFinanceService::BAD_RANGE);
})->with([
    'backwards' => ['2026-06-30', '2026-06-01'],
    'too long' => ['2025-01-01', '2026-06-30'],
]);

it('pages through entries without a query per entry', function (): void {
    OrderItem::factory()->purchased()->count(21)
        ->sequence(fn ($sequence) => ['order_id' => financeOrder($this, $this->atelier->id)->id])
        ->create(['created_at' => '2026-06-10']);

    DB::enableQueryLog();
    $first = financeGql($this, $this->owner, FINANCE_ENTRIES, ['list' => 'COSTS'])->json('data.atelierFinanceEntries');
    $orderLoads = collect(DB::getQueryLog())->filter(fn ($q) => str_starts_with($q['query'], 'select "id", "blueprint" from "orders"'));
    DB::disableQueryLog();
    $second = financeGql($this, $this->owner, FINANCE_ENTRIES, ['list' => 'COSTS', 'page' => 2])->json('data.atelierFinanceEntries');

    expect($orderLoads)->toHaveCount(1)
        ->and($first['entries'])->toHaveCount(20)
        ->and($first['hasMore'])->toBeTrue()
        ->and($second['entries'])->toHaveCount(1)
        ->and($second['hasMore'])->toBeFalse()
        ->and(collect([...$first['entries'], ...$second['entries']])->pluck('id')->unique())->toHaveCount(21);
});

it('matches the admin lists filtered by the same atelier and dates', function (): void {
    $inside = financePayment($this, 10_000, '2026-06-30 23:00');
    financePayment($this, 4_000, '2026-07-01 01:00');
    $personal = financePayment($this, 2_000, '2026-06-10', ['order_id' => financeOrder($this, null)->id]);
    $arrived = financePayout($this, 9_000, ['status' => PayoutStatus::Success, 'transferred_at' => '2026-06-30 23:00', 'created_at' => '2026-05-01']);
    $personalPayout = financePayout($this, 3_000, ['order_id' => $personal->order_id, 'status' => PayoutStatus::Success, 'transferred_at' => '2026-06-10']);

    $range = ['from' => '2026-06-01', 'until' => '2026-06-30'];
    $paidIn = financeTotal($this, 'PAYMENTS')['totalPesewas'];
    $paidOut = financeTotal($this, 'PAID_OUT')['totalPesewas'];

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    app('auth')->forgetGuards();
    $this->actingAs($admin);

    Livewire\Livewire::test(ListPayments::class)
        ->filterTable('atelier', $this->atelier->id)
        ->filterTable('paid_at_range', $range)
        ->assertCanSeeTableRecords([$inside])
        ->assertCanNotSeeTableRecords([$personal])
        ->assertTableColumnSummarySet('amount', 'total', $paidIn);

    Livewire\Livewire::test(ListPayouts::class)
        ->filterTable('atelier', $this->atelier->id)
        ->filterTable('status', PayoutStatus::Success->value)
        ->filterTable('transferred_at_range', $range)
        ->assertCanSeeTableRecords([$arrived])
        ->assertCanNotSeeTableRecords([$personalPayout])
        ->assertTableColumnSummarySet('net_amount', 'total', $paidOut);
});
