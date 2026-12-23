<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('treats a suspended user as signed out on the API', function (): void {
    $user = User::factory()->create(['deactivated_at' => now()]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/graphql', ['query' => '{ me { id } }']);

    expect($response->json('errors.0.message'))->toBe('Unauthenticated.');
});

it('deletes the bearer token a suspended user sends', function (): void {
    $user = User::factory()->create(['deactivated_at' => now()]);
    $token = $user->createToken('phone')->plainTextToken;

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/graphql', ['query' => '{ me { id } }'])
        ->assertJsonPath('errors.0.message', 'Unauthenticated.');

    expect($user->tokens()->count())->toBe(0);
});

it('refuses to sign a suspended user in with a clear message', function (): void {
    $user = User::factory()->create(['deactivated_at' => now()]);

    expect(fn () => app(AuthService::class)->loginSession($user))
        ->toThrow(ValidationException::class, 'Your account is suspended.');
});

it('lets the user back in once a timed suspension has ended', function (): void {
    $user = User::factory()->create([
        'deactivated_at' => now()->subDay(),
        'deactivated_until' => now()->subMinute(),
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/graphql', ['query' => '{ me { id } }'])
        ->assertJsonPath('data.me.id', $user->id);
});

it('keeps a timed suspension in force until it ends', function (): void {
    $user = User::factory()->create([
        'deactivated_at' => now(),
        'deactivated_until' => now()->addHours(24),
    ]);

    expect($user->isSuspended())->toBeTrue();
});

it('lifts only timed suspensions that have ended', function (): void {
    $expired = User::factory()->create([
        'deactivated_at' => now()->subDay(),
        'deactivated_until' => now()->subMinute(),
    ]);
    $running = User::factory()->create([
        'deactivated_at' => now(),
        'deactivated_until' => now()->addHour(),
    ]);
    $indefinite = User::factory()->create(['deactivated_at' => now()]);

    $this->artisan('users:lift-expired-suspensions')->assertSuccessful();

    expect($expired->fresh()->deactivated_at)->toBeNull();
    expect($expired->fresh()->deactivated_until)->toBeNull();
    expect($running->fresh()->deactivated_at)->not->toBeNull();
    expect($indefinite->fresh()->deactivated_at)->not->toBeNull();
});
