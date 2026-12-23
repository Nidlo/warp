<?php

declare(strict_types=1);

use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Models\DesignerProfile;
use App\Models\Notification;
use App\Models\Order;
use App\Models\User;
use App\Services\Order\OrderNotificationService;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeOrder(?string $clientId = null, ?string $clientPhone = '+233241111111'): Order
{
    $designer = User::factory()->designer()->create([
        'phone' => '+233207777777',
        'first_name' => 'Kojo',
        'last_name' => 'Atelier',
    ]);
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    return Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $clientId,
        'client_phone' => $clientPhone,
        'status' => OrderStatus::Ready->value,
        'blueprint' => ['garment_type' => 'Kaba and Slit'],
    ]);
}

it('notifies the designer (not the client) when the client confirms delivery', function () {
    $client = User::factory()->client()->create(['first_name' => 'Ama']);
    $order = makeOrder(clientId: $client->id);

    app(OrderNotificationService::class)
        ->notifyStatusUpdate($order, OrderStatus::Delivered, $client);

    // Designer received the bell entry.
    $designerNotif = Notification::query()
        ->where('user_id', $order->designer_id)
        ->where('type', NotificationType::OrderStatusChanged->value)
        ->first();
    expect($designerNotif)->not->toBeNull();
    expect($designerNotif->body)->toContain('confirmed delivery');

    // Client did NOT get bounced their own action back as a notification.
    $clientNotif = Notification::query()
        ->where('user_id', $client->id)
        ->where('type', NotificationType::OrderStatusChanged->value)
        ->first();
    expect($clientNotif)->toBeNull();
});

it('notifies the client (not the designer) when the designer marks the order delivered', function () {
    $client = User::factory()->client()->create();
    $order = makeOrder(clientId: $client->id);

    app(OrderNotificationService::class)
        ->notifyStatusUpdate($order, OrderStatus::Delivered, $order->designer);

    expect(Notification::query()->where('user_id', $client->id)->count())->toBe(1);
    expect(Notification::query()->where('user_id', $order->designer_id)->count())->toBe(0);
});

it('falls back to notifying the client when no actor is given (legacy callers)', function () {
    $client = User::factory()->client()->create();
    $order = makeOrder(clientId: $client->id);

    app(OrderNotificationService::class)
        ->notifyStatusUpdate($order, OrderStatus::Ready);

    expect(Notification::query()->where('user_id', $client->id)->count())->toBe(1);
});

it('pushes an in-app notification to a linked client on internal order creation', function () {
    $client = User::factory()->client()->create([
        'phone' => '+233241111111',
        'first_name' => 'Ama',
    ]);
    $order = makeOrder(clientId: $client->id);

    app(OrderNotificationService::class)->notifyOrderCreated($order);

    $clientNotif = Notification::query()
        ->where('user_id', $client->id)
        ->where('type', NotificationType::OrderCreated->value)
        ->first();
    expect($clientNotif)->not->toBeNull();
    expect($clientNotif->body)->toContain('Kaba and Slit');

    // Designer also gets their existing bell entry.
    expect(
        Notification::query()
            ->where('user_id', $order->designer_id)
            ->where('type', NotificationType::OrderCreated->value)
            ->count()
    )->toBe(1);
});

it('does not push to a phantom client when the order is a walk-in (no client_id)', function () {
    $order = makeOrder(clientId: null, clientPhone: '+233241111111');

    app(OrderNotificationService::class)->notifyOrderCreated($order);

    // Only the designer bell. Walk-in clients have no app account to push to.
    expect(
        Notification::query()
            ->where('type', NotificationType::OrderCreated->value)
            ->count()
    )->toBe(1);
});

it('tells a walk-in client by SMS to confirm delivery when the order is Ready', function () {
    config(['app.frontend_url' => 'https://nidlo.test']);

    $captured = [];
    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')
        ->withArgs(function (string $phone, string $message) use (&$captured) {
            $captured[] = $message;

            return true;
        });
    app()->instance(SmsService::class, $sms);

    $order = makeOrder(clientId: null, clientPhone: '+233241111111');

    app(OrderNotificationService::class)
        ->notifyStatusUpdate($order, OrderStatus::Ready, $order->designer);

    expect($captured[0])->toContain('confirm once you receive it');
});

it('tells a linked client through their notification choices, naming the order', function () {
    Illuminate\Support\Facades\Event::fake();
    $captured = [];
    $sms = Mockery::mock(SmsService::class);
    $sms->allows('send')->andReturnUsing(function (string $phone, string $message) use (&$captured): bool {
        $captured[] = $message;

        return true;
    });
    $client = User::factory()->client()->create([
        'phone' => '+233241111111',
        'last_active_at' => now()->subHour(),
        'notification_preferences' => ['orders' => ['sms' => false]],
    ]);
    $order = makeOrder(clientId: $client->id);
    $order->update(['client_phone' => '+233241111111']);
    notificationService($sms);

    app(OrderNotificationService::class)
        ->notifyStatusUpdate($order, OrderStatus::Ready, $order->designer);

    $bell = \App\Models\Notification::query()->where('user_id', $client->id)->sole();
    expect($captured)->toBeEmpty()
        ->and($bell->body)->toBe("Your order {$order->displayReference()} is ready. Tap to confirm once you receive it.");
});

it('names the order in a status update', function () {
    Illuminate\Support\Facades\Event::fake();
    $client = User::factory()->client()->create();
    $order = makeOrder(clientId: $client->id);
    notificationService();

    app(OrderNotificationService::class)
        ->notifyStatusUpdate($order, OrderStatus::Sewing, $order->designer);

    expect(\App\Models\Notification::query()->where('user_id', $client->id)->sole()->body)
        ->toBe('Order NID-'.strtoupper(substr($order->id, -8)).' is now Sewing');
});

it('gives orders created in the same minute different references', function () {
    $references = Order::factory()->count(20)->create()->map(fn (Order $order) => $order->displayReference());

    expect($references->unique())->toHaveCount(20);
});

it('appends the order deep-link to client SMS so they can tap straight through', function () {
    config(['app.frontend_url' => 'https://nidlo.test']);

    $captured = [];
    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')
        ->withArgs(function (string $phone, string $message) use (&$captured) {
            $captured[] = ['phone' => $phone, 'message' => $message];

            return true;
        });
    app()->instance(SmsService::class, $sms);

    $order = makeOrder(clientId: null, clientPhone: '+233241111111');

    app(OrderNotificationService::class)
        ->notifyStatusUpdate($order, OrderStatus::Delivered, $order->designer);

    expect($captured)->toHaveCount(1);
    expect($captured[0]['message'])->toContain(
        "View: https://nidlo.test/orders/{$order->id}"
    );
    // The substantive copy still leads, the link rides along at the end.
    expect($captured[0]['message'])->toContain('Your order has been delivered');
});

it('tells the other party about an edit in the app, not by direct SMS', function () {
    Illuminate\Support\Facades\Event::fake();
    $sms = Mockery::mock(SmsService::class);
    $sms->shouldNotReceive('send');
    $noSms = ['orders' => ['sms' => false]];
    $client = User::factory()->client()->create(['first_name' => 'Ama', 'notification_preferences' => $noSms]);
    $order = makeOrder(clientId: $client->id);
    $order->designer->update(['notification_preferences' => $noSms]);
    notificationService($sms);

    app(OrderNotificationService::class)->notifyOrderEdited($order, ['deadline'], $order->designer);
    app(OrderNotificationService::class)->notifyOrderEdited($order, ['fabric'], $client);

    $reference = $order->displayReference();
    expect(\App\Models\Notification::query()->where('user_id', $client->id)->sole()->body)
        ->toBe("Your designer updated order {$reference}. Changes: deadline.")
        ->and(\App\Models\Notification::query()->where('user_id', $order->designer_id)->sole()->title)
        ->toBe('Order updated');
});

it('still texts a walk-in client when the designer edits their order', function () {
    $captured = [];
    $sms = Mockery::mock(SmsService::class);
    $sms->allows('send')->andReturnUsing(function (string $phone, string $message) use (&$captured): bool {
        $captured[] = $phone;

        return true;
    });
    app()->instance(SmsService::class, $sms);
    $order = makeOrder(clientId: null, clientPhone: '+233241111111');

    app(OrderNotificationService::class)->notifyOrderEdited($order, ['deadline'], $order->designer);

    expect($captured)->toBe(['+233241111111']);
});
