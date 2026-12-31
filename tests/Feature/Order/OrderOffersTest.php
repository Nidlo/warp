<?php

declare(strict_types=1);

use App\Enums\OrderActivityKind;
use App\Enums\OrderOfferState;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderActivity;
use App\Models\OrderOffer;
use App\Models\User;
use App\Services\Order\OrderOfferService;
use App\Services\Order\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const OFFERS_PROPOSE = 'mutation ($input: ProposeOrderPriceInput!) { proposeOrderPrice(input: $input) { id status offers { id authorId amount deadline message state createdAt } } }';
const OFFERS_ACCEPT = 'mutation ($id: ID!) { acceptOffer(offerId: $id) { id status confirmedPrice deadline offers { id state } } }';
const OFFERS_DECLINE = 'mutation ($id: ID!) { declineOffer(offerId: $id) { id status offers { id state } } }';
const OFFERS_RESPOND = 'mutation ($input: RespondToOrderInput!) { respondToOrder(input: $input) { id status confirmedPrice } }';

/** @param array<string, mixed> $variables */
function offersGql(User $actor, string $query, array $variables): TestResponse
{
    return test()->actingAs($actor, 'sanctum')->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}

function offersError(TestResponse $response): ?string
{
    $validation = $response->json('errors.0.extensions.validation');

    return $validation !== null ? array_values($validation)[0][0] : $response->json('errors.0.message');
}

beforeEach(function (): void {
    $this->client = User::factory()->client()->create(['first_name' => 'Kofi', 'last_name' => 'Mensah']);
    $this->designer = User::factory()->designer()->create(['first_name' => 'Ama', 'last_name' => 'Owusu']);
    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->designer->id,
        'budget_min' => 15000,
        'budget_max' => 50000,
        'status' => OrderStatus::Pending,
        'deadline' => now()->startOfDay()->addDays(20),
    ]);
    $this->offer = fn (User $author, array $state = []): OrderOffer => OrderOffer::factory()->create([
        'order_id' => $this->order->id, 'author_id' => $author->id, 'amount' => 45000, ...$state,
    ]);
});

it('lets the designer offer a price and deadline and tells the client', function (): void {
    $deadline = now()->startOfDay()->addDays(30);

    offersGql($this->designer, OFFERS_PROPOSE, ['input' => [
        'orderId' => $this->order->id, 'amount' => 60000, 'deadline' => $deadline->toISOString(), 'message' => 'Beading takes longer.',
    ]])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.proposeOrderPrice.status', 'pending')
        ->assertJsonPath('data.proposeOrderPrice.offers.0.authorId', $this->designer->id)
        ->assertJsonPath('data.proposeOrderPrice.offers.0.amount', 60000)
        ->assertJsonPath('data.proposeOrderPrice.offers.0.message', 'Beading takes longer.')
        ->assertJsonPath('data.proposeOrderPrice.offers.0.state', 'open');

    $order = $this->order->fresh();
    expect($order->confirmed_price)->toBeNull()
        ->and($order->deadline->equalTo($this->order->deadline))->toBeTrue()
        ->and($order->openOffer->deadline->equalTo($deadline))->toBeTrue();

    $notification = $this->client->notifications()->sole();
    expect($notification->title)->toBe('New offer from your designer')
        ->and($notification->body)->toBe('Ama Owusu offered GHS 600.00, ready by '.$deadline->format('j M Y').', for this order.')
        ->and($notification->action_url)->toBe("/orders/{$this->order->id}");
});

it('confirms the order at the offered price and deadline and keeps the history', function (): void {
    $deadline = now()->startOfDay()->addDays(30);
    $first = ($this->offer)($this->designer, ['amount' => 60000]);
    offersGql($this->client, OFFERS_PROPOSE, ['input' => ['orderId' => $this->order->id, 'amount' => 55000, 'deadline' => $deadline->toISOString()]])
        ->assertJsonMissingPath('errors');
    $second = $this->order->openOffer()->sole();

    offersGql($this->designer, OFFERS_ACCEPT, ['id' => $second->id])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.acceptOffer.status', 'confirmed')
        ->assertJsonPath('data.acceptOffer.confirmedPrice', 55000)
        ->assertJsonPath('data.acceptOffer.offers', [
            ['id' => $first->id, 'state' => 'countered'],
            ['id' => $second->id, 'state' => 'accepted'],
        ]);

    expect($this->order->fresh()->deadline->equalTo($deadline))->toBeTrue()
        ->and(OrderActivity::query()->pluck('kind')->all())
        ->toEqualCanonicalizing([OrderActivityKind::PriceChanged, OrderActivityKind::DeadlineChanged]);
    expect($this->client->notifications()->where('title', 'New price accepted')->sole()->body)
        ->toBe('Ama Owusu accepted GHS 550.00, ready by '.$deadline->format('j M Y').', as the agreed price and deadline.');
});

it('leaves the deadline alone when the offer had none', function (): void {
    $offer = ($this->offer)($this->designer);

    offersGql($this->client, OFFERS_ACCEPT, ['id' => $offer->id])->assertJsonMissingPath('errors');

    expect($this->order->fresh()->deadline->equalTo($this->order->deadline))->toBeTrue()
        ->and(OrderActivity::query()->where('kind', 'deadline_changed')->exists())->toBeFalse();
});

it('declines an offer without touching the order and tells its author', function (): void {
    $offer = ($this->offer)($this->designer);

    offersGql($this->client, OFFERS_DECLINE, ['id' => $offer->id])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.declineOffer.status', 'pending')
        ->assertJsonPath('data.declineOffer.offers.0.state', 'declined');

    expect($this->order->fresh()->confirmed_price)->toBeNull()
        ->and($this->designer->notifications()->sole()->body)
        ->toBe('Kofi Mensah declined your offer of GHS 450.00. You can send another.');

    offersGql($this->designer, OFFERS_PROPOSE, ['input' => ['orderId' => $this->order->id, 'amount' => 40000]])
        ->assertJsonMissingPath('errors');
    expect($this->order->offers()->pluck('state')->all())->toBe([OrderOfferState::Declined, OrderOfferState::Open]);
});

it('closes an unanswered offer when its author sends a newer one', function (): void {
    ($this->offer)($this->client);

    offersGql($this->client, OFFERS_PROPOSE, ['input' => ['orderId' => $this->order->id, 'amount' => 47000]])
        ->assertJsonMissingPath('errors');

    expect($this->order->offers()->pluck('state')->all())->toBe([OrderOfferState::Closed, OrderOfferState::Open]);
});

it('refuses to accept or decline an offer that is no longer the open one', function (string $mutation): void {
    $older = ($this->offer)($this->designer, ['state' => OrderOfferState::Countered]);
    ($this->offer)($this->designer, ['amount' => 48000]);

    expect(offersError(offersGql($this->client, $mutation, ['id' => $older->id])))->toBe(OrderOfferService::NOT_OPEN);
    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($older->fresh()->state)->toBe(OrderOfferState::Countered);
})->with([OFFERS_ACCEPT, OFFERS_DECLINE]);

it('lets nobody answer their own offer', function (string $mutation, string $message): void {
    $offer = ($this->offer)($this->designer);

    expect(offersError(offersGql($this->designer, $mutation, ['id' => $offer->id])))->toBe($message)
        ->and($offer->fresh()->state)->toBe(OrderOfferState::Open);
})->with([
    [OFFERS_ACCEPT, 'You cannot accept your own price proposal.'],
    [OFFERS_DECLINE, "You can't decline your own offer."],
]);

it('gives outsiders the same answer for a real offer and a made-up one', function (string $mutation): void {
    $offer = ($this->offer)($this->designer);
    $stranger = User::factory()->client()->create();

    foreach ([$offer->id, '0198c0de-0000-7000-8000-000000000000', 'nonsense'] as $id) {
        expect(offersError(offersGql($stranger, $mutation, ['id' => $id])))->toBe(OrderOfferService::NOT_YOURS);
    }
    expect($offer->fresh()->state)->toBe(OrderOfferState::Open);
})->with([OFFERS_ACCEPT, OFFERS_DECLINE]);

it('refuses a deadline that has passed, when sent and when accepted', function (): void {
    $input = ['orderId' => $this->order->id, 'amount' => 45000];
    expect(offersError(offersGql($this->designer, OFFERS_PROPOSE, ['input' => [...$input, 'deadline' => now()->subDays(2)->toISOString()]])))
        ->toBe(OrderOfferService::DEADLINE_PASSED);
    expect(offersError(offersGql($this->designer, OFFERS_PROPOSE, ['input' => [...$input, 'deadline' => 'soon-ish']])))
        ->toBe('The deadline is not a valid date.');
    expect($this->order->offers()->count())->toBe(0);

    offersGql($this->designer, OFFERS_PROPOSE, ['input' => [...$input, 'deadline' => now()->startOfDay()->toISOString()]])
        ->assertJsonMissingPath('errors');
    $offer = $this->order->openOffer()->sole();

    $this->travel(2)->days();
    expect(offersError(offersGql($this->client, OFFERS_ACCEPT, ['id' => $offer->id])))->toBe(OrderOfferService::OFFERED_DEADLINE_PASSED)
        ->and($offer->fresh()->state)->toBe(OrderOfferState::Open);
});

it('names the day the sender picked, even from a market ahead of UTC', function (): void {
    $offer = OrderOffer::factory()->make(['deadline' => '2027-06-14 23:00:00']);

    expect($offer->deadlineLabel())->toBe('15 Jun 2027');
});

it('closes the open offer when the order ends', function (string $end): void {
    $offer = ($this->offer)($this->client);

    if ($end === 'cancelled') {
        app(OrderService::class)->cancelOrder($this->order, $this->client);
    } else {
        offersGql($this->designer, OFFERS_RESPOND, ['input' => ['orderId' => $this->order->id, 'action' => 'decline']])
            ->assertJsonPath('data.respondToOrder.status', 'declined');
    }

    expect($offer->fresh()->state)->toBe(OrderOfferState::Closed);
    expect(offersError(offersGql($this->designer, OFFERS_ACCEPT, ['id' => $offer->id])))->toBe(OrderOfferService::NOT_OPEN);
})->with(['cancelled', 'declined']);

it('lets the designer confirm in one step only up to the budget', function (): void {
    $accept = fn (int $price): TestResponse => offersGql($this->designer, OFFERS_RESPOND, [
        'input' => ['orderId' => $this->order->id, 'action' => 'accept', 'acceptedPrice' => $price],
    ]);
    $offer = ($this->offer)($this->designer, ['amount' => 60000]);

    expect(offersError($accept(50001)))->toBe(OrderOfferService::ABOVE_BUDGET);
    expect(offersError($accept(60000)))->toBe(OrderOfferService::ABOVE_BUDGET);
    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($offer->fresh()->state)->toBe(OrderOfferState::Open);

    $accept(50000)->assertJsonPath('data.respondToOrder.status', 'confirmed')
        ->assertJsonPath('data.respondToOrder.confirmedPrice', 50000);
    expect($offer->fresh()->state)->toBe(OrderOfferState::Closed);
});

it('accepts the client\'s own offer above the budget, with its deadline', function (): void {
    $deadline = now()->startOfDay()->addDays(40);
    $offer = ($this->offer)($this->client, ['amount' => 70000, 'deadline' => $deadline]);

    offersGql($this->designer, OFFERS_RESPOND, ['input' => ['orderId' => $this->order->id, 'action' => 'accept', 'acceptedPrice' => 70000]])
        ->assertJsonPath('data.respondToOrder.confirmedPrice', 70000);

    expect($offer->fresh()->state)->toBe(OrderOfferState::Accepted)
        ->and($this->order->fresh()->deadline->equalTo($deadline))->toBeTrue();
});

it('does not cap the price on an order with no client account', function (): void {
    $this->order->update(['client_id' => null, 'client_name' => 'Walk-in']);

    offersGql($this->designer, OFFERS_RESPOND, ['input' => ['orderId' => $this->order->id, 'action' => 'accept', 'acceptedPrice' => 90000]])
        ->assertJsonPath('data.respondToOrder.confirmedPrice', 90000);
});

it('reads open offers for a list of orders without a query per order', function (): void {
    $query = '{ myOrders { data { id counterPrice counterMessage counterPriceAt counterPriceBy { id } } } }';
    $count = function () use ($query): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        offersGql($this->client, $query, [])->assertJsonMissingPath('errors');

        return count(DB::getQueryLog());
    };
    ($this->offer)($this->designer);
    $count();
    $one = $count();

    Order::factory()->count(4)->create(['client_id' => $this->client->id])
        ->each(fn (Order $order) => OrderOffer::factory()->create(['order_id' => $order->id, 'author_id' => $order->designer_id]));

    expect($count())->toBe($one);
    offersGql($this->client, '{ myOrders { data { counterPriceBy { id } } } }', [])
        ->assertJsonCount(5, 'data.myOrders.data');
});

it('carries a waiting proposal over the migration in both directions', function (): void {
    $migration = require database_path('migrations/2026_12_31_000002_create_order_offers_table.php');
    ($this->offer)($this->client, ['amount' => 41000, 'message' => 'Can you do 410?']);
    ($this->offer)($this->designer, ['state' => OrderOfferState::Declined]);

    $migration->down();
    expect(Schema::hasTable('order_offers'))->toBeFalse();
    $row = DB::table('orders')->where('id', $this->order->id)->first();
    expect($row->counter_price)->toBe(41000)
        ->and($row->counter_message)->toBe('Can you do 410?')
        ->and($row->counter_price_by)->toBe($this->client->id);

    $migration->up();
    expect(Schema::hasColumn('orders', 'counter_price'))->toBeFalse();
    $offer = OrderOffer::query()->sole();
    expect($offer->amount)->toBe(41000)
        ->and($offer->author_id)->toBe($this->client->id)
        ->and($offer->state)->toBe(OrderOfferState::Open);
});
