<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Pages\Auth\Login;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

// ── Phase 0 (PHASE0-006) — wide content ──────────────────────────

it('configures the admin panel with maxContentWidth=Full', function (): void {
    $panel = Filament::getPanel('admin');

    expect($panel->getMaxContentWidth())->toBe(MaxWidth::Full);
});

// ── Magic-link disabled (AUTH-006) ────────────────────────────────

it('renders the stock Filament login form with no magic-link field', function (): void {
    $response = $this->get('/admin/login');

    $response->assertSuccessful();
    // Stock Filament Login exposes only email + password + remember. There
    // is no `magic_link` form field in the rendered HTML.
    $response->assertDontSee('magic_link', false);
    $response->assertDontSee('Send magic link');
    $response->assertDontSee('Magic link');
    // Sanity: the standard fields ARE present (Filament Livewire renders
    // inputs with id="data.email" / id="data.password").
    $response->assertSee('id="data.email"', false);
    $response->assertSee('id="data.password"', false);
});

// ── Login throttle (AUTH-005) ─────────────────────────────────────

it('throttles login attempts after 5 failures within a minute', function (): void {
    // Filament's Login::authenticate() calls $this->rateLimit(5). The 6th
    // failed attempt within a minute trips the throttle and returns a
    // throttled-notification Livewire response (no exception leaks).
    $component = Livewire\Livewire::test(Login::class);

    for ($i = 0; $i < 5; $i++) {
        $component
            ->fillForm([
                'email' => 'nonexistent@nidlo.test',
                'password' => 'wrong-pw-attempt-'.$i,
            ])
            ->call('authenticate');
    }

    // The 6th attempt should be rate-limited; assert that no further
    // failure-validation error is set on `data.email` (which is the
    // signal Filament uses for "credentials wrong"); the throttle path
    // returns null and surfaces a notification instead.
    $component
        ->fillForm([
            'email' => 'nonexistent@nidlo.test',
            'password' => 'wrong-pw-final',
        ])
        ->call('authenticate')
        ->assertNotified();
});
