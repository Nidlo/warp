<?php

declare(strict_types=1);

use App\Http\Middleware\UseAdminSessionCookie;
use App\Models\User;
use Database\Seeders\AdminRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(AdminRoleSeeder::class);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
});

it('does not open the panel for an app session, even an admin\'s', function (): void {
    $this->actingAs($this->admin, 'web')
        ->get('/admin')
        ->assertRedirect('/admin/login');
});

it('opens the panel for an admin-guard session', function (): void {
    $response = $this->actingAs($this->admin, 'admin')->get('/admin');

    expect($response->status())->toBeIn([200, 302]);
    expect((string) $response->headers->get('Location'))->not->toContain('/admin/login');
});

it('keeps an admin login out of the app session', function (): void {
    $this->actingAs($this->admin, 'admin')
        ->postJson('/graphql', ['query' => '{ me { id } }'])
        ->assertJsonPath('errors.0.message', 'Unauthenticated.');
});

it('uses its own session cookie for admin pages and their Livewire requests', function (string $path, bool $admin): void {
    $default = config('session.cookie');

    (new UseAdminSessionCookie)->handle(Request::create($path), fn () => response('ok'));

    expect(config('session.cookie'))->toBe($admin ? $default.'_admin' : $default);
})->with([
    'panel page' => ['/admin/users', true],
    'livewire update' => ['/livewire/update', true],
    'graphql' => ['/graphql', false],
    'impersonation entry' => ['/impersonation/enter/abc', false],
]);

it('limits the panel to the configured addresses', function (): void {
    config(['admin.allowed_ips' => ['10.20.0.0/16']]);

    $this->actingAs($this->admin, 'admin')
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->get('/admin')
        ->assertNotFound();

    $allowed = $this->actingAs($this->admin, 'admin')
        ->withServerVariables(['REMOTE_ADDR' => '10.20.4.5'])
        ->get('/admin');

    expect($allowed->status())->not->toBe(404);
});

it('applies no address limit when none is configured', function (): void {
    config(['admin.allowed_ips' => []]);

    $response = $this->actingAs($this->admin, 'admin')
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->get('/admin');

    expect($response->status())->not->toBe(404);
});

it('checks role permissions for staff signed in on the admin guard', function (): void {
    // Support is not a super-admin, so only its role permissions open the
    // verification queue. Fails if permissions resolve on the admin guard.
    $support = User::factory()->create();
    $support->assignRole('support');

    $this->actingAs($support, 'admin')
        ->get('/admin/verification-documents')
        ->assertOk();
});
