<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A provider-verified email may sign in to an existing account only when
 * that account verified the same email. Otherwise anyone could type a
 * victim's email into their own profile and wait for the victim's Google
 * sign-in to land in the attacker's account.
 */
it('signs in to the account that verified the email', function (): void {
    $owner = User::factory()->create([
        'email' => 'ama@example.com',
        'email_verified_at' => now(),
    ]);

    $result = app(AuthService::class)->findOrCreateBySocialProvider(
        provider: 'google',
        providerId: 'google-ama',
        email: 'ama@example.com',
        firstName: 'Ama',
        lastName: null,
    );

    expect($result['user']->id)->toBe($owner->id)
        ->and($result['is_new'])->toBeFalse()
        ->and($owner->fresh()->google_id)->toBe('google-ama');
});

it('never signs in to an account that only typed the email in', function (): void {
    $squatter = User::factory()->create([
        'email' => 'ama@example.com',
        'email_verified_at' => null,
    ]);

    $result = app(AuthService::class)->findOrCreateBySocialProvider(
        provider: 'google',
        providerId: 'google-ama',
        email: 'ama@example.com',
        firstName: 'Ama',
        lastName: null,
    );

    expect($result['user']->id)->not->toBe($squatter->id)
        ->and($result['is_new'])->toBeTrue()
        ->and($result['user']->email)->toBe('ama@example.com')
        ->and($result['user']->email_verified_at)->not->toBeNull()
        ->and($squatter->fresh()->google_id)->toBeNull()
        // The unverified claim is released to the proven owner.
        ->and($squatter->fresh()->email)->toBeNull();
});
