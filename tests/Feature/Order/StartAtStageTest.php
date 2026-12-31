<?php

declare(strict_types=1);

use App\Enums\PaymentScheduleStage;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\PaymentScheduleItem;
use App\Models\StageTemplate;
use App\Models\User;
use App\Services\Order\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const START_AT = 'mutation ($input: UpdateOrderStatusInput!) { updateOrderStatus(input: $input) { id status currentStepId } }';
const START_AT_ORDER = 'query ($id: ID!) { order(id: $id) { status updates { fromStatus toStatus skipped step { name } } paymentSummary { installments { stage owedPesewas } } } }';

beforeEach(function (): void {
    $this->designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $this->designer->id, 'is_accepting_orders' => true]);
    $this->client = User::factory()->client()->create();
    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->designer->id,
        'budget_min' => 15000,
        'budget_max' => 50000,
    ]);
});

it('starts production at Sewing and records the earlier stages as skipped, not done', function (): void {
    startAtAccept($this->designer, $this->order);

    startAtAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'sewing', 'acceptUnpaidDeposit' => true])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.updateOrderStatus.status', 'sewing');

    $updates = startAtView($this->client, $this->order)->json('data.order.updates');
    $start = collect($updates)->firstWhere('toStatus', 'sewing');
    expect($start['fromStatus'])->toBe('confirmed')
        ->and($start['skipped'])->toBe(['fabric_ready', 'cutting'])
        ->and(collect($updates)->pluck('toStatus')->all())->not->toContain('fabric_ready', 'cutting');

    startAtAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'finishing'])
        ->assertJsonPath('data.updateOrderStatus.status', 'finishing');
    expect(collect(startAtView($this->client, $this->order)->json('data.order.updates'))->firstWhere('toStatus', 'finishing')['skipped'])
        ->toBe([]);
});

it('starts an order on its own stages at a later stage', function (): void {
    startAtTemplate($this->designer);
    startAtAccept($this->designer, $this->order);
    $steps = $this->order->steps()->orderBy('position')->get();
    $bead = $steps->firstWhere('name', 'Bead');

    startAtAdvance($this->designer, [
        'orderId' => $this->order->id,
        'status' => 'finishing',
        'stepId' => $bead->id,
        'acceptUnpaidDeposit' => true,
    ])->assertJsonMissingPath('errors')
        ->assertJsonPath('data.updateOrderStatus.status', 'finishing')
        ->assertJsonPath('data.updateOrderStatus.currentStepId', $bead->id);

    $start = collect(startAtView($this->client, $this->order)->json('data.order.updates'))->firstWhere('step.name', 'Bead');
    expect($start['skipped'])->toBe($steps->where('position', '<', $bead->position)->pluck('id')->values()->all());

    $press = $steps->firstWhere('name', 'Press');
    startAtAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'finishing', 'stepId' => $press->id])
        ->assertJsonPath('data.updateOrderStatus.currentStepId', $press->id);
});

it('moves one stage at a time once production has started', function (): void {
    startAtAccept($this->designer, $this->order);
    startAtAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'cutting', 'acceptUnpaidDeposit' => true]);

    expect(startAtAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'finishing'])->json('errors.0.extensions.validation.status.0'))
        ->toBe("Cannot transition from 'cutting' to 'finishing'.");
    expect($this->order->refresh()->status->value)->toBe('cutting');
});

it('refuses a stage two ahead on the order\'s own stages once production has started', function (): void {
    startAtTemplate($this->designer);
    startAtAccept($this->designer, $this->order);
    $steps = $this->order->steps()->orderBy('position')->get();
    startAtAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'fabric_ready', 'stepId' => $steps[0]->id, 'acceptUnpaidDeposit' => true]);

    expect(startAtAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'sewing', 'stepId' => $steps[2]->id])->json('errors.0.extensions.validation.stepId.0'))
        ->toBe(OrderService::STALE_STEP);
});

it('still asks about an unpaid deposit when production starts past the first stage', function (): void {
    startAtAccept($this->designer, $this->order);

    expect(startAtAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'sewing'])->json('errors.0.extensions.code'))
        ->toBe('DEPOSIT_NOT_PAID');
    expect($this->order->refresh()->status->value)->toBe('confirmed');
});

it('leaves the payment schedule as it was', function (): void {
    startAtAccept($this->designer, $this->order);
    PaymentScheduleItem::factory()->for($this->order)->percent(5000, PaymentScheduleStage::AtConfirmation)->create(['position' => 0]);
    PaymentScheduleItem::factory()->for($this->order)->percent(2500, PaymentScheduleStage::AtFabricReady)->create(['position' => 1]);
    PaymentScheduleItem::factory()->for($this->order)->percent(2500, PaymentScheduleStage::AtReady)->create(['position' => 2]);
    $before = startAtView($this->designer, $this->order)->json('data.order.paymentSummary.installments');

    startAtAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'sewing', 'acceptUnpaidDeposit' => true])
        ->assertJsonMissingPath('errors');

    $after = startAtView($this->designer, $this->order)->json('data.order.paymentSummary.installments');
    expect($after)->toBe($before)
        ->and(collect($after)->firstWhere('stage', 'at_fabric_ready')['owedPesewas'])->toBe(8000)
        ->and(PaymentScheduleItem::query()->where('order_id', $this->order->id)->count())->toBe(3);
});

it('does not let the client choose where production starts', function (): void {
    startAtAccept($this->designer, $this->order);

    startAtAdvance($this->client, ['orderId' => $this->order->id, 'status' => 'sewing', 'acceptUnpaidDeposit' => true])
        ->assertJsonPath('errors.0.message', fn (string $message): bool => $message !== '');
    expect($this->order->refresh()->status->value)->toBe('confirmed');
});

function startAtTemplate(User $designer): void
{
    $template = StageTemplate::create(['user_id' => $designer->id, 'name' => 'Beaded gowns', 'is_default' => true]);
    $template->steps()->createMany([
        ['name' => 'Fabric', 'position' => 1, 'maps_to' => 'fabric_ready'],
        ['name' => 'Cut', 'position' => 2, 'maps_to' => 'cutting'],
        ['name' => 'Sew', 'position' => 3, 'maps_to' => 'sewing'],
        ['name' => 'Bead', 'position' => 4, 'maps_to' => 'finishing'],
        ['name' => 'Press', 'position' => 5, 'maps_to' => 'finishing'],
        ['name' => 'Ready', 'position' => 6, 'maps_to' => 'ready'],
    ]);
}

function startAtAccept(User $designer, Order $order): void
{
    test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($input: RespondToOrderInput!) { respondToOrder(input: $input) { id status } }',
        'variables' => ['input' => ['orderId' => $order->id, 'action' => 'accept', 'acceptedPrice' => 32000]],
    ])->assertJsonPath('data.respondToOrder.status', 'confirmed');
}

/**
 * @param  array<string, mixed>  $input
 */
function startAtAdvance(User $user, array $input): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'sanctum')
        ->postJson('/graphql', ['query' => START_AT, 'variables' => ['input' => $input]]);
}

function startAtView(User $user, Order $order): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'sanctum')
        ->postJson('/graphql', ['query' => START_AT_ORDER, 'variables' => ['id' => $order->id]]);
}
