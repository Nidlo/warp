<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\DesignerProfile;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderUpdate;
use App\Models\StageTemplate;
use App\Models\User;
use App\Services\Order\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const ADVANCE = 'mutation ($input: UpdateOrderStatusInput!) { updateOrderStatus(input: $input) { id status currentStepId } }';
const ORDER_STEPS = 'query ($id: ID!) { order(id: $id) { status currentStepId steps { id name position mapsTo } updates { toStatus step { name } } } }';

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

it('leaves orders on Nidlo stages when there is no custom default', function (): void {
    stepsAccept($this->designer, $this->order);

    expect($this->order->steps()->count())->toBe(0);

    stepsAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'fabric_ready', 'acceptUnpaidDeposit' => true])
        ->assertJsonPath('data.updateOrderStatus.status', 'fabric_ready')
        ->assertJsonPath('data.updateOrderStatus.currentStepId', null);
});

it('copies the default template onto the order when it is confirmed', function (): void {
    beadingDefault($this->designer);
    stepsAccept($this->designer, $this->order);

    $steps = $this->order->steps()->get();
    expect($steps->pluck('name')->all())->toBe(['Fabric', 'Cut', 'Sew', 'Bead', 'Press', 'Ready'])
        ->and($this->order->refresh()->current_step_id)->toBeNull();
});

it('copies the default onto an internal order', function (): void {
    beadingDefault($this->designer);

    $id = $this->actingAs($this->designer, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($input: CreateInternalOrderInput!) { createInternalOrder(input: $input) { id } }',
        'variables' => ['input' => [
            'garmentType' => 'kaba_and_slit',
            'budgetMin' => 30000,
            'budgetMax' => 35000,
            'deadline' => now()->addDays(14)->toIso8601String(),
        ]],
    ])->assertJsonMissingPath('errors')->json('data.createInternalOrder.id');

    expect(Order::query()->findOrFail($id)->steps()->count())->toBe(6);
});

it('keeps the order stages when the template changes later', function (): void {
    $template = beadingDefault($this->designer);
    stepsAccept($this->designer, $this->order);

    $template->steps()->where('name', 'Bead')->update(['name' => 'Embroider']);
    $template->delete();

    expect($this->order->steps()->pluck('name')->all())->toContain('Bead');
});

it('walks every production status in order, with stages in between, and the client sees the stage names', function (): void {
    beadingDefault($this->designer);
    stepsAccept($this->designer, $this->order);
    $statuses = [];

    foreach ($this->order->steps()->get() as $step) {
        $statuses[] = stepsAdvance($this->designer, [
            'orderId' => $this->order->id,
            'status' => $step->maps_to->value,
            'stepId' => $step->id,
            'acceptUnpaidDeposit' => true,
        ])->assertJsonMissingPath('errors')->json('data.updateOrderStatus.status');
    }

    expect($statuses)->toBe(['fabric_ready', 'cutting', 'sewing', 'finishing', 'finishing', 'ready'])
        ->and($this->order->refresh()->ready_at)->not->toBeNull();

    $seen = $this->actingAs($this->client, 'sanctum')
        ->postJson('/graphql', ['query' => ORDER_STEPS, 'variables' => ['id' => $this->order->id]])
        ->assertJsonMissingPath('errors')->json('data.order');

    expect(array_column($seen['steps'], 'name'))->toBe(['Fabric', 'Cut', 'Sew', 'Bead', 'Press', 'Ready'])
        ->and($seen['currentStepId'])->toBe($seen['steps'][5]['id'])
        ->and(collect($seen['updates'])->pluck('step.name')->filter()->values()->all())
        ->toEqualCanonicalizing(['Fabric', 'Cut', 'Sew', 'Bead', 'Press', 'Ready']);
});

it('moves to a stage that shares the status without changing it or texting the client', function (): void {
    beadingDefault($this->designer);
    stepsAccept($this->designer, $this->order);
    $steps = $this->order->steps()->get()->values();
    foreach ($steps->take(4) as $step) {
        stepsAdvance($this->designer, ['orderId' => $this->order->id, 'status' => $step->maps_to->value, 'stepId' => $step->id, 'acceptUnpaidDeposit' => true]);
    }
    $notifications = Notification::query()->where('user_id', $this->client->id)->count();

    stepsAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'finishing', 'stepId' => $steps[4]->id])
        ->assertJsonPath('data.updateOrderStatus.status', 'finishing')
        ->assertJsonPath('data.updateOrderStatus.currentStepId', $steps[4]->id);

    $last = OrderUpdate::query()->where('step_id', $steps[4]->id)->sole();
    expect(Notification::query()->where('user_id', $this->client->id)->count())->toBe($notifications)
        ->and($last->step_id)->toBe($steps[4]->id)
        ->and($last->from_status)->toBe(OrderStatus::Finishing)
        ->and($last->to_status)->toBe(OrderStatus::Finishing);
});

it('still asks about the deposit on the first stage', function (): void {
    beadingDefault($this->designer);
    stepsAccept($this->designer, $this->order);
    $first = $this->order->steps()->first();

    stepsAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'fabric_ready', 'stepId' => $first->id])
        ->assertJsonPath('errors.0.extensions.code', 'DEPOSIT_NOT_PAID');

    expect($this->order->refresh()->status)->toBe(OrderStatus::Confirmed);
});

it('refuses a stage that is not the next one once production has started', function (): void {
    beadingDefault($this->designer);
    stepsAccept($this->designer, $this->order);
    $steps = $this->order->steps()->get();
    stepsAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'fabric_ready', 'stepId' => $steps[0]->id, 'acceptUnpaidDeposit' => true]);

    stepsAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'sewing', 'stepId' => $steps[2]->id])
        ->assertJsonPath('errors.0.extensions.validation.stepId.0', 'This order has moved on. Refresh and try again.');

    expect($this->order->refresh()->status)->toBe(OrderStatus::FabricReady);
});

it('starts the stages again when a paused order resumes', function (): void {
    beadingDefault($this->designer);
    stepsAccept($this->designer, $this->order);
    $first = $this->order->steps()->first();
    stepsAdvance($this->designer, ['orderId' => $this->order->id, 'status' => 'fabric_ready', 'stepId' => $first->id, 'acceptUnpaidDeposit' => true]);

    $service = app(OrderService::class);
    $service->pause($this->order->refresh(), $this->designer, 'Client wants a new colour');
    $service->resume($this->order->refresh(), $this->designer, now()->addDays(20)->toDateString());

    expect($this->order->refresh()->status)->toBe(OrderStatus::Confirmed)
        ->and($this->order->current_step_id)->toBeNull();
});

function beadingDefault(User $designer): StageTemplate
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

    return $template;
}

function stepsAccept(User $designer, Order $order): void
{
    test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($input: RespondToOrderInput!) { respondToOrder(input: $input) { id status } }',
        'variables' => ['input' => ['orderId' => $order->id, 'action' => 'accept', 'acceptedPrice' => 32000]],
    ])->assertJsonPath('data.respondToOrder.status', 'confirmed');
}

/**
 * @param  array<string, mixed>  $input
 */
function stepsAdvance(User $designer, array $input): TestResponse
{
    return test()->actingAs($designer, 'sanctum')
        ->postJson('/graphql', ['query' => ADVANCE, 'variables' => ['input' => $input]]);
}
