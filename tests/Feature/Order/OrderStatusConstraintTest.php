<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('allows every OrderStatus enum value at the DB level', function (string $status) {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => $status,
    ]);

    expect($order->fresh()->status->value)->toBe($status);
})->with(array_map(fn ($c) => $c->value, OrderStatus::cases()));

it('rejects bad status strings via DB CHECK constraint (BE-ORDER-14 / BE-M12)', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => 'pending',
    ]);

    // Bypass the model layer (Eloquent + enum cast would block this earlier)
    // and hit the DB directly — exactly the path a typo'd one-off SQL fix
    // could take in production. The CHECK constraint must catch it.
    expect(fn () => DB::table('orders')
        ->where('id', $order->id)
        ->update(['status' => 'totally_made_up_status']))
        ->toThrow(\Illuminate\Database\QueryException::class);
});
