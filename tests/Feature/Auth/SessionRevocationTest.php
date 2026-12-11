<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureSessionIsValid;
use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;

uses(RefreshDatabase::class);

function meFromBrowser(object $test, User $user, int $sessionGeneration): \Illuminate\Testing\TestResponse
{
    return $test->actingAs($user)
        ->withSession([EnsureSessionIsValid::GENERATION_KEY => $sessionGeneration])
        ->withHeaders(['Referer' => 'http://localhost:3000/', 'Origin' => 'http://localhost:3000'])
        ->postJson('/graphql', ['query' => '{ me { id } }']);
}

it('keeps a browser session opened under the current generation signed in', function (): void {
    $user = User::factory()->create();

    meFromBrowser($this, $user, 0)->assertJsonPath('data.me.id', $user->id);
});

it('signs out a session opened before the user signed out everywhere', function (): void {
    $user = User::factory()->create();

    app(AuthService::class)->revokeAllSessions($user);

    $response = meFromBrowser($this, $user, 0);

    expect($response->json('errors.0.message'))->toBe('Unauthenticated.');
    expect($response->json('data'))->toBeNull();
});

it('revokes sessions the same way on the redis session driver', function (): void {
    config(['session.driver' => 'redis']);
    $user = User::factory()->create();

    app(AuthService::class)->revokeAllSessions($user);

    expect(meFromBrowser($this, $user, 0)->json('errors.0.message'))->toBe('Unauthenticated.');
});

it('lets a session opened after the revocation through', function (): void {
    $user = User::factory()->create();

    app(AuthService::class)->revokeAllSessions($user);

    meFromBrowser($this, $user, 1)->assertJsonPath('data.me.id', $user->id);
});

it('stamps the current generation on every web login', function (): void {
    $user = User::factory()->create();
    $user->forceFill(['session_generation' => 4])->save();

    event(new Login('web', $user, false));

    expect(Session::get(EnsureSessionIsValid::GENERATION_KEY))->toBe(4);
});

it('soft-deleting an account revokes its sessions', function (): void {
    $user = User::factory()->create();

    app(AuthService::class)->softDeleteUser($user);

    expect(User::withTrashed()->find($user->id)->session_generation)->toBe(1);
});
