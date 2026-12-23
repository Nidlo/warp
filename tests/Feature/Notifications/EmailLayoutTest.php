<?php

declare(strict_types=1);

use App\Enums\NotificationType;
use App\Models\User;

beforeEach(function (): void {
    config(['app.frontend_url' => 'https://app.nidlo.test']);
});

it('renders the client sign-in code once inside the shared layout', function (): void {
    $html = view('emails.otp', ['code' => '482913', 'minutes' => 10])->render();

    expect(substr_count($html, '482913'))->toBe(1)
        ->and($html)->toContain('Your Nidlo sign-in code')
        ->and($html)->toContain('https://app.nidlo.test/brand/nidlo-icon-dark-128.png')
        ->and($html)->toContain('Where every stitch begins.')
        ->and($html)->toContain('border-radius: 16px');
});

it('renders the admin code with the admin brand label', function (): void {
    $html = view('emails.admin-otp', [
        'code' => '771204',
        'ttlMinutes' => 5,
        'recipientName' => 'Ama',
    ])->render();

    expect(substr_count($html, '771204'))->toBe(1)
        ->and($html)->toContain('Nidlo Admin')
        ->and($html)->toContain('Hi Ama,');
});

it('renders a notification with its action button and unsubscribe footer', function (): void {
    $recipient = User::factory()->make(['email' => 'kofi@nidlo.test']);

    $html = view('emails.notification', [
        'title' => 'Your order is ready',
        'body' => 'Pick it up any time.',
        'actionUrl' => 'https://app.nidlo.test/orders/1',
        'actionLabel' => 'View order',
        'type' => NotificationType::OrderStatusChanged,
        'recipient' => $recipient,
        'frontendUrl' => 'https://app.nidlo.test',
        'unsubscribeUrl' => 'https://api.nidlo.test/unsubscribe?sig=abc',
    ])->render();

    expect($html)->toContain('Your order is ready')
        ->and($html)->toContain('View order')
        ->and($html)->toContain('border-radius: 12px')
        ->and($html)->toContain('kofi@nidlo.test')
        ->and($html)->toContain('https://api.nidlo.test/unsubscribe?sig=abc')
        ->and($html)->toContain('Where every stitch begins');
});

it('renders the unsubscribed confirmation with a link to preferences', function (): void {
    $html = view('emails.unsubscribed', [
        'recipient' => User::factory()->make(),
        'frontendUrl' => 'https://app.nidlo.test',
    ])->render();

    expect($html)->toContain('Unsubscribed')
        ->and($html)->toContain('https://app.nidlo.test/notifications/preferences');
});
