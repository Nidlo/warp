<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('clears the FCM token on logout so a different user signing in next does not inherit pushes', function () {
    $user = User::factory()->client()->create([
        'fcm_token' => 'previous-user-fcm-token',
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation { logout }',
    ]);

    $response->assertSuccessful();
    expect($response->json('data.logout'))->toBeTrue();
    expect($user->fresh()->fcm_token)->toBeNull();
});

it('is a no-op when no token was registered', function () {
    $user = User::factory()->client()->create([
        'fcm_token' => null,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation { logout }',
    ]);

    $response->assertSuccessful();
    expect($response->json('data.logout'))->toBeTrue();
    expect($user->fresh()->fcm_token)->toBeNull();
});
