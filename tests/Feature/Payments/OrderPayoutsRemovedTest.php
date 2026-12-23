<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('does not expose payouts for arbitrary orders', function (): void {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '{ orderPayouts(orderId: "00000000-0000-0000-0000-000000000000") { id recipientPhone } }',
    ]);

    expect($response->json('errors.0.message'))
        ->toContain('Cannot query field "orderPayouts"');
});
