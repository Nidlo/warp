<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // Use a real signing broadcaster so channel authorization is checked
    // (the null broadcaster approves everything), and register the app's
    // channels on it.
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
        'broadcasting.connections.reverb.options.host' => 'localhost',
    ]);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');
});

it('authorises a private channel from the app session cookie', function (): void {
    $user = User::factory()->client()->create();

    // A signed-in browser session, as the PWA holds it: saved server-side
    // and sent only as the session cookie, so the route has to start the
    // session from that cookie to see the user.
    $store = app('session')->driver();
    $store->start();
    $store->put(auth('web')->getName(), $user->id);
    $store->save();
    $sessionId = $store->getId();
    $store->flush();

    $response = $this->withCredentials()
        ->withCookie(config('session.cookie'), $sessionId)
        ->withHeaders(['Origin' => 'http://localhost:3000', 'Referer' => 'http://localhost:3000/'])
        ->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-user.{$user->id}",
        ]);

    $response->assertOk();
    expect($response->json('auth'))->toStartWith('test-key:');
});

it('refuses a private channel without a session', function (): void {
    $user = User::factory()->client()->create();

    $this->withHeaders(['Origin' => 'http://localhost:3000'])
        ->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-user.{$user->id}",
        ])
        ->assertUnauthorized();
});
