<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Permission::firstOrCreate(['name' => 'user.view', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
});

// ── /admin/health (OPS-006) ────────────────────────────────────────

it('returns 200 with status keys on /admin/health when DB is up', function (): void {
    $response = $this->get('/admin/health');

    $response->assertStatus(200);
    $response->assertJsonStructure(['db', 'queue', 'reverb', 'timestamp', 'app_version']);
    $response->assertJson(['db' => 'ok']);
});

it('strips session middleware on /admin/health (no XSRF cookie issued)', function (): void {
    $response = $this->get('/admin/health');

    expect($response->headers->getCookies())->toBeEmpty();
});

// ── robots.txt (OPS-007) ───────────────────────────────────────────

it('publishes a robots.txt that disallows /admin', function (): void {
    $robots = file_get_contents(public_path('robots.txt'));

    expect($robots)->toContain('Disallow: /admin');
});

// ── Security headers (OPS-008) ─────────────────────────────────────

it('sets X-Frame-Options DENY + frame-ancestors CSP on the admin login page', function (): void {
    $response = $this->get('/admin/login');

    $response->assertStatus(200);
    $response->assertHeader('X-Frame-Options', 'DENY');
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

    $csp = $response->headers->get('Content-Security-Policy');
    expect($csp)->toContain("frame-ancestors 'none'");
    expect($csp)->toContain("default-src 'self'");
    expect($csp)->toContain('https://ik.imagekit.io');
});

// ── Rate limit (OPS-003) ───────────────────────────────────────────

it('rate-limits admin-panel requests after 60 within a minute', function (): void {
    // Reset any state from prior tests
    RateLimiter::clear('admin-panel:'.request()->ip());

    // Simulate 60 successful hits to /admin/login (the limiter keys by IP).
    for ($i = 0; $i < 60; $i++) {
        $this->get('/admin/login');
    }

    // 61st request should be throttled.
    $this->get('/admin/login')->assertStatus(429);
});
