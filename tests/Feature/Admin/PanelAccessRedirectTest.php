<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\AdminRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(AdminRoleSeeder::class);
});

it('redirects an authenticated non-admin to login instead of a hard 403', function (): void {
    // A perfectly valid user who simply isn't an admin. Pre-fix this hit a
    // dead-end 403 the user could only escape by clearing cookies.
    $client = User::factory()->create();

    $response = $this->actingAs($client)->get('/admin');

    $response->assertRedirect('/admin/login');
    // And the session was torn down so the next request starts clean.
    expect(auth('admin')->check())->toBeFalse();
});

it('lets a super-admin through to the panel', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $response = $this->actingAs($admin)->get('/admin');

    // 200 (dashboard) or 302 to a default panel page - anything but the
    // 403 / login-bounce the non-admin gets.
    expect($response->status())->toBeIn([200, 302]);
    if ($response->status() === 302) {
        expect($response->headers->get('Location'))->not->toContain('/admin/login');
    }
});

it('does NOT weaken authorization - the non-admin still cannot reach a resource', function (): void {
    $client = User::factory()->create();

    // Users resource is super-admin gated. The non-admin must not reach it;
    // they're bounced to login, NOT served the page.
    $response = $this->actingAs($client)->get('/admin/users');

    $response->assertRedirect('/admin/login');
    $response->assertDontSee('Users', false);
});

it('passes unauthenticated requests through to Filament Authenticate', function (): void {
    // EnsurePanelAccess only acts on resolved users; the unauthenticated
    // case is Filament Authenticate's job. Either way the visitor lands on
    // the login page, never a 403.
    $response = $this->get('/admin');

    $response->assertRedirect('/admin/login');
});

it('breaks the loop: the denied user is logged out so the login redirect lands clean', function (): void {
    $client = User::factory()->create();

    // Hit the panel as a denied user -> bounced to login. Because the
    // middleware logged them out, FOLLOWING that redirect lands on a
    // working 200 login page rather than looping back through the deny.
    $response = $this->actingAs($client)->followingRedirects()->get('/admin');

    $response->assertSuccessful();
    expect(auth('admin')->check())->toBeFalse();
});
