<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
});

it('redirects unauthenticated visitors to /admin/login', function (): void {
    $response = $this->get('/admin');

    $response->assertStatus(302);
    $response->assertRedirect('/admin/login');
});

it('grants /admin to a super-admin', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $this->actingAs($admin)
        ->get('/admin')
        ->assertSuccessful();
});

it('returns 403 for a regular user without an admin role', function (): void {
    $regular = User::factory()->client()->create();

    $this->actingAs($regular)
        ->get('/admin')
        ->assertForbidden();
});

it('returns 403 for a suspended super-admin (deactivated_at set)', function (): void {
    $admin = User::factory()->create([
        'deactivated_at' => now(),
    ]);
    $admin->assignRole('super-admin');

    $this->actingAs($admin)
        ->get('/admin')
        ->assertForbidden();
});
