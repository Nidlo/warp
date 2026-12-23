<?php

declare(strict_types=1);

use App\Models\DesignerInvitation;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps a client\'s orders and client profile after they become a designer', function (): void {
    $client = User::factory()->client()->create();
    $client->clientProfile()->create();
    $order = Order::factory()->create(['client_id' => $client->id]);
    $code = DesignerInvitation::issue(null)['code'];

    $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($code: String) { becomeDesigner(inviteCode: $code) { isDesigner } }',
        'variables' => ['code' => $code],
    ])->assertJsonPath('data.becomeDesigner.isDesigner', true);

    $client->refresh();
    expect($client->clientProfile)->not->toBeNull()
        ->and($order->fresh()->client_id)->toBe($client->id);

    $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '{ myOrders { data { id } } }',
    ])->assertJsonPath('data.myOrders.data.0.id', $order->id);
});
