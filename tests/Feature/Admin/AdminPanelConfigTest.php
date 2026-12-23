<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Filament\Pages\Auth\Login;
use Filament\Support\Enums\MaxWidth;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

// ── Phase 0 (PHASE0-006) - wide content ──────────────────────────

it('configures the admin panel with maxContentWidth=Full', function (): void {
    $panel = Filament::getPanel('admin');

    expect($panel->getMaxContentWidth())->toBe(MaxWidth::Full);
});

// ── Nidlo theme ──────────────────────────────────────────────────

it('uses the Nidlo palette with copper primary and warm gray', function (): void {
    $colors = Filament::getPanel('admin')->getColors();

    expect($colors['primary'][600])->toBe('129, 66, 0')
        ->and($colors['gray'][900])->toBe('26, 22, 18')
        ->and($colors)->toHaveKeys(['danger', 'success', 'warning', 'info']);
});

it('self-hosts Open Sans so the admin CSP font-src self is enough', function (): void {
    $panel = Filament::getPanel('admin');

    expect($panel->getFontFamily())->toBe('Open Sans')
        ->and($panel->getFontProvider())->toBe(LocalFontProvider::class);
});

it('registers the Nidlo admin stylesheet', function (): void {
    $ids = collect(FilamentAsset::getStyles())->map->getId();

    expect($ids)->toContain('nidlo-admin');
});

it('renders the Nidlo logo and stylesheet on the login page', function (): void {
    $response = $this->get('/admin/login');

    $response->assertSuccessful();
    $response->assertSee('class="nidlo-logo"', false);
    $response->assertSee('nidlo-admin.css', false);
    $response->assertDontSee('fonts.bunny.net', false);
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
