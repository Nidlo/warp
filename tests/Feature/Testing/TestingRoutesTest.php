<?php

declare(strict_types=1);

use App\Models\DesignerInvitation;
use App\Models\Notification;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

it('signs a new client in with a verified email', function () {
    $this->postJson('/__testing/login', ['email' => 'Client@Test.Nidlo.Local'])
        ->assertOk()
        ->assertJsonStructure(['id', 'email', 'phone', 'emailVerifiedAt', 'isDesigner', 'isOnboarded'])
        ->assertJsonPath('isDesigner', false);

    $user = User::query()->where('email', 'client@test.nidlo.local')->firstOrFail();

    expect($user->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($user, 'web');
});

it('creates an onboarded designer when asked', function () {
    $this->postJson('/__testing/login', [
        'email' => 'designer@test.nidlo.local',
        'role' => 'designer',
        'onboarded' => true,
    ])->assertOk();

    $user = User::query()->where('email', 'designer@test.nidlo.local')->firstOrFail();

    expect($user->isDesigner())->toBeTrue()
        ->and($user->onboarded_at)->not->toBeNull();
});

it('creates a phone-only account when given a phone', function () {
    $this->postJson('/__testing/login', ['phone' => '+233241234567', 'onboarded' => true])
        ->assertOk()
        ->assertJsonPath('phone', '+233241234567')
        ->assertJsonPath('emailVerifiedAt', null);

    $user = User::query()->where('phone', '+233241234567')->firstOrFail();
    expect($user->email)->toBeNull();
    $this->assertAuthenticatedAs($user, 'web');
});

it('rejects an invalid email', function () {
    $this->postJson('/__testing/login', ['email' => 'not-an-email'])
        ->assertUnprocessable();
});

it('issues a usable designer invite code', function () {
    $code = $this->postJson('/__testing/designer-invite')->assertOk()->json('code');

    expect(DesignerInvitation::query()->where('code_hash', DesignerInvitation::hashCode($code))->first()?->isUsable())
        ->toBeTrue();
});

it('sends the signed-in client an order update with a working link', function () {
    $this->postJson('/__testing/login', ['email' => 'client@test.nidlo.local'])->assertOk();

    $response = $this->postJson('/__testing/notify')->assertOk();

    $order = Order::query()->findOrFail($response->json('orderId'));
    $notification = Notification::query()->findOrFail($response->json('notificationId'));

    expect($notification->action_url)->toBe('/orders/'.$order->id)
        ->and($notification->body)->toBe('Order '.$order->displayReference().' is now Sewing')
        ->and($order->designer->isDesigner())->toBeTrue();

    $this->get(parse_url($response->json('link'), PHP_URL_PATH).'?'.parse_url($response->json('link'), PHP_URL_QUERY))
        ->assertRedirect(config('app.frontend_url').'/orders/'.$order->id);
});

it('refuses to send an update without a session', function () {
    $this->postJson('/__testing/notify')->assertUnauthorized();

    expect(Order::query()->count())->toBe(0);
});

it('clears rate-limit counters between runs', function () {
    RateLimiter::hit('e2e-counter');

    $this->postJson('/__testing/reset')->assertNoContent();

    expect(RateLimiter::attempts('e2e-counter'))->toBe(0);
});

it('answers 404 outside the testing environment', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->postJson('/__testing/login', ['email' => 'x@test.nidlo.local'])->assertNotFound();
    $this->postJson('/__testing/designer-invite')->assertNotFound();
    $this->postJson('/__testing/notify')->assertNotFound();
    $this->postJson('/__testing/reset')->assertNotFound();

    expect(User::query()->count())->toBe(0);
});
