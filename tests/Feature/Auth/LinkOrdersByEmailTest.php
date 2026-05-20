<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('claims a designer-parked email-only order on user signup', function (): void {
    // Designer creates an External order for a client they only know by
    // email. Later the client signs up with that same email - their
    // freshly-created user record should now own that order.
    $designer = User::factory()->designer()->create();

    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => null,
        'client_email' => 'futureclient@example.com',
        'client_phone' => null,
        'status' => OrderStatus::Pending,
    ]);

    $newUser = User::factory()->create([
        'email' => 'futureclient@example.com',
        'phone' => null,
    ]);

    $claimed = app(AuthService::class)->linkOrdersByEmail($newUser);

    expect($claimed)->toBe(1);
    expect($order->fresh()->client_id)->toBe($newUser->id);
});

it('matches the parked email case-insensitively', function (): void {
    // Postgres is case-sensitive by default on equality. The link helper
    // forces LOWER on both sides so "FutureClient@Example.com" parked
    // by the designer still claims for a "futureclient@example.com"
    // signup (and vice versa).
    $designer = User::factory()->designer()->create();

    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => null,
        'client_email' => 'FutureClient@Example.com',
        'status' => OrderStatus::Pending,
    ]);

    $newUser = User::factory()->create([
        'email' => 'futureclient@example.com',
    ]);

    $claimed = app(AuthService::class)->linkOrdersByEmail($newUser);

    expect($claimed)->toBe(1);
    expect($order->fresh()->client_id)->toBe($newUser->id);
});

it('no-ops when the user has no email on record', function (): void {
    $newUser = User::factory()->create(['email' => null]);

    expect(app(AuthService::class)->linkOrdersByEmail($newUser))->toBe(0);
});

it('does not steal orders parked for a different email', function (): void {
    $designer = User::factory()->designer()->create();

    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => null,
        'client_email' => 'someone-else@example.com',
        'status' => OrderStatus::Pending,
    ]);

    $newUser = User::factory()->create([
        'email' => 'mine@example.com',
    ]);

    $claimed = app(AuthService::class)->linkOrdersByEmail($newUser);

    expect($claimed)->toBe(0);
    expect($order->fresh()->client_id)->toBeNull();
});
