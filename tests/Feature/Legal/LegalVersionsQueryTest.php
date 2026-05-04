<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('returns the configured terms + privacy versions', function () {
    config()->set('legal.terms_version', '2026-05-03');
    config()->set('legal.privacy_version', '2026-04-15');

    $response = $this->postJson('/graphql', [
        'query' => '{ legalVersions { termsVersion privacyVersion } }',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.legalVersions.termsVersion'))->toBe('2026-05-03');
    expect($response->json('data.legalVersions.privacyVersion'))->toBe('2026-04-15');
});

it('does not require auth (legal versions are public)', function () {
    // Anyone — including guests — can read the current version so the
    // re-accept prompt can fire before login state is established.
    $response = $this->postJson('/graphql', [
        'query' => '{ legalVersions { termsVersion } }',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.legalVersions.termsVersion'))->not->toBeNull();
});

it('exposes terms_accepted_version on the me query for client-side comparison', function () {
    config()->set('legal.terms_version', '2026-06-01');

    $user = \App\Models\User::create([
        'phone' => '+233241234777',
        'is_verified' => true,
        'terms_accepted_at' => now(),
        'terms_accepted_version' => '2026-03-01', // stale
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '{ me { id termsAcceptedVersion } legalVersions { termsVersion } }',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.me.termsAcceptedVersion'))->toBe('2026-03-01');
    expect($response->json('data.legalVersions.termsVersion'))->toBe('2026-06-01');

    // Frontend mismatch check — this is what FE-NIDLO-SETTINGS-05 will do.
    expect($response->json('data.me.termsAcceptedVersion'))
        ->not->toBe($response->json('data.legalVersions.termsVersion'));
});

it('acceptUpdatedTerms stamps the current version on the authed user', function () {
    config()->set('legal.terms_version', '2026-06-01');

    $user = \App\Models\User::create([
        'phone' => '+233241234778',
        'is_verified' => true,
        'terms_accepted_at' => now()->subYear(),
        'terms_accepted_version' => '2025-01-01',
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation { acceptUpdatedTerms { id termsAcceptedVersion } }',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.acceptUpdatedTerms.termsAcceptedVersion'))
        ->toBe('2026-06-01');

    $user->refresh();
    expect($user->terms_accepted_version)->toBe('2026-06-01');
    expect($user->terms_accepted_at?->isToday())->toBeTrue();
});

it('acceptUpdatedTerms rejects unauthed callers', function () {
    $response = $this->postJson('/graphql', [
        'query' => 'mutation { acceptUpdatedTerms { id } }',
    ]);

    expect($response->json('errors'))->not->toBeEmpty();
});
