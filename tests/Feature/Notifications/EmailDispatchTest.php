<?php

declare(strict_types=1);

use App\Enums\NotificationCategory;
use App\Enums\NotificationType;
use App\Models\AuditLog;
use App\Models\NotificationConsent;
use App\Models\User;
use App\Services\Notification\NotificationEmailComposer;
use App\Services\Notification\NotificationService;
use App\Services\Notification\ResendMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'services.resend.key' => 'test-resend-key',
        'services.resend.from_address' => 'noreply@nidlo.test',
        'services.resend.from_name' => 'Nidlo',
    ]);
});

// ── ResendMailer no-op safety ──────────────────────────────────────

it('ResendMailer is a no-op when RESEND_API_KEY is empty (dev path)', function (): void {
    config(['services.resend.key' => '']);

    $result = app(ResendMailer::class)->send('a@b.test', 'Hi', '<p>hi</p>');

    expect($result)->toBeNull();
});

// ── NotificationService email branch - toggle on / off ─────────────

it('dispatches email via the mailer when wantsChannel(email) is true', function (): void {
    $user = User::factory()->create([
        'email' => 'bobble@example.com',
        'last_active_at' => now(),
        'notification_preferences' => [
            NotificationCategory::Payments->value => ['email' => true, 'push' => false, 'sms' => false],
        ],
    ]);

    $mailer = Mockery::mock(ResendMailer::class);
    $mailer->allows('isConfigured')->andReturn(true);
    $mailer->shouldReceive('send')->once()->withArgs(function (string $to, string $subject, string $html, ?string $unsubUrl) {
        expect($to)->toBe('bobble@example.com');
        expect($subject)->toBe('Payment confirmed');
        expect($html)->toContain('Nidlo');
        expect($unsubUrl)->toContain('/notifications/unsubscribe/');
        expect($unsubUrl)->toContain('signature=');

        return true;
    });
    app()->instance(ResendMailer::class, $mailer);

    app(NotificationService::class)->send(
        $user,
        NotificationType::PaymentConfirmed,
        'Your payment is confirmed',
        'GHS 250 has cleared.',
    );
});

it('skips email dispatch when wantsChannel(email) is false', function (): void {
    $user = User::factory()->create([
        'email' => 'silent@example.com',
        'last_active_at' => now(),
        'notification_preferences' => [
            NotificationCategory::Orders->value => ['email' => false, 'push' => false, 'sms' => false],
        ],
    ]);

    $mailer = Mockery::mock(ResendMailer::class);
    $mailer->shouldNotReceive('send');
    app()->instance(ResendMailer::class, $mailer);

    app(NotificationService::class)->send(
        $user,
        NotificationType::OrderStatusChanged,
        'Order moved',
        'Now in Cutting.',
    );
});

it('skips email dispatch when the user has no email on file', function (): void {
    $user = User::factory()->create([
        'email' => null,
        'last_active_at' => now(),
        'notification_preferences' => [],
    ]);

    $mailer = Mockery::mock(ResendMailer::class);
    $mailer->shouldNotReceive('send');
    app()->instance(ResendMailer::class, $mailer);

    app(NotificationService::class)->send(
        $user,
        NotificationType::PaymentConfirmed,
        'No email on file',
        'But we still create the in-app row.',
    );
});

it('does not blow up in send() if Resend throws (in-app row still created)', function (): void {
    $user = User::factory()->create([
        'email' => 'flake@example.com',
        'last_active_at' => now(),
        'notification_preferences' => [
            NotificationCategory::Payments->value => ['email' => true, 'push' => false, 'sms' => false],
        ],
    ]);

    $mailer = Mockery::mock(ResendMailer::class);
    $mailer->allows('isConfigured')->andReturn(true);
    $mailer->shouldReceive('send')->once()->andThrow(new RuntimeException('resend down'));
    app()->instance(ResendMailer::class, $mailer);

    $notification = app(NotificationService::class)->send(
        $user,
        NotificationType::PaymentConfirmed,
        'Try',
        'Body',
    );

    expect($notification)->not->toBeNull();
    expect($user->notifications()->count())->toBe(1);
});

// ── Category defaults ──────────────────────────────────────────────

it('puts email + sms on payments by default', function (): void {
    expect(NotificationType::PaymentReceived->category()->defaultChannels())
        ->toContain('email')->toContain('sms')->toContain('push');
    expect(NotificationType::PayoutProcessed->category())->toBe(NotificationCategory::Payments);
});

it('puts email + push on order updates by default (no sms spam)', function (): void {
    foreach ([
        NotificationType::OrderCreated,
        NotificationType::OrderStatusChanged,
        NotificationType::VerificationApproved,
        NotificationType::DisputeResolved,
    ] as $type) {
        expect($type->category()->defaultChannels())
            ->toContain('email')->toContain('push')->not->toContain('sms');
    }
});

it('keeps messages on in-app and push only (too chatty for email/sms)', function (): void {
    expect(NotificationType::MessageReceived->category()->defaultChannels())->toBe(['in_app', 'push']);
});

// ── Unsubscribe route ──────────────────────────────────────────────

it('turns email off for every category when the signed unsubscribe URL is hit', function (): void {
    $user = User::factory()->create([
        'email' => 'unsubme@example.com',
        'notification_preferences' => [
            NotificationCategory::Orders->value => ['email' => true, 'push' => true],
            NotificationCategory::Payments->value => ['email' => true, 'push' => true],
        ],
    ]);

    $url = URL::signedRoute('notifications.unsubscribe', ['user' => $user->getKey()]);

    $this->post($url)->assertSuccessful();

    $fresh = $user->fresh();
    foreach (NotificationCategory::cases() as $category) {
        expect($fresh->notification_preferences[$category->value]['email'])->toBeFalse();
    }
    expect($fresh->notification_preferences[NotificationCategory::Orders->value]['push'])->toBeTrue();
});

it('audit-logs notification.unsubscribed_via_email with the count of channels turned off', function (): void {
    $user = User::factory()->create([
        'email' => 'audit@example.com',
        'notification_preferences' => [
            NotificationCategory::Orders->value => ['email' => true],
            NotificationCategory::Payments->value => ['email' => true],
        ],
    ]);

    $url = URL::signedRoute('notifications.unsubscribe', ['user' => $user->getKey()]);
    $this->post($url);

    $log = AuditLog::query()->where('action', 'notification.unsubscribed_via_email')->first();
    expect($log)->not->toBeNull();
    expect($log->subject_id)->toBe($user->id);
    expect($log->metadata['channels_off'])->toBeGreaterThanOrEqual(2);
    expect($log->metadata['source'])->toBe('email_link');
});

it('rejects an unsubscribe URL with a tampered signature with 403', function (): void {
    $user = User::factory()->create();
    $url = URL::signedRoute('notifications.unsubscribe', ['user' => $user->getKey()]);

    // Strip the signature query param entirely → middleware should 403.
    $tampered = preg_replace('/(\?|&)signature=[^&]+/', '', $url);

    $this->get($tampered)->assertForbidden();
    $this->post($tampered)->assertForbidden();
});

it('also accepts POST for RFC 8058 List-Unsubscribe-Post=One-Click', function (): void {
    $user = User::factory()->create([
        'email' => 'oneclick@example.com',
        'notification_preferences' => [
            NotificationCategory::Orders->value => ['email' => true],
        ],
    ]);

    $url = URL::signedRoute('notifications.unsubscribe', ['user' => $user->getKey()]);
    $this->call('POST', $url, ['List-Unsubscribe' => 'One-Click'])->assertSuccessful();

    expect($user->fresh()->notification_preferences[NotificationCategory::Orders->value]['email'])->toBeFalse();
});

it('only asks for confirmation when the link is opened', function (): void {
    $user = User::factory()->create([
        'email' => 'scanner@example.com',
        'notification_preferences' => [
            NotificationCategory::Orders->value => ['email' => true],
        ],
    ]);

    $url = URL::signedRoute('notifications.unsubscribe', ['user' => $user->getKey()]);

    $this->get($url)
        ->assertSuccessful()
        ->assertSee('Stop Nidlo emails?')
        ->assertSee('method="POST"', false)
        ->assertSee('action="'.e($url).'"', false);

    expect($user->fresh()->notification_preferences[NotificationCategory::Orders->value]['email'])->toBeTrue()
        ->and(NotificationConsent::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'notification.unsubscribed_via_email')->exists())->toBeFalse();
});

// ── NotificationEmailComposer ──────────────────────────────────────

it('composes the email payload with subject + html + unsubscribe url', function (): void {
    $user = User::factory()->create(['email' => 'composer@example.com']);
    $payload = app(NotificationEmailComposer::class)->compose(
        $user,
        NotificationType::OrderCreated,
        'New order from Ama',
        'A 2-piece Kaba & Slit, due 2026-06-15.',
        ['order_id' => 'abc'],
        'http://nidlo.test:3000/orders/abc',
    );

    expect($payload['subject'])->toBe('New order on Nidlo');
    expect($payload['html'])->toContain('A 2-piece Kaba');
    expect($payload['html'])->toContain('Nidlo');
    expect($payload['html'])->toContain('http://nidlo.test:3000/orders/abc');
    expect($payload['unsubscribeUrl'])->toContain('/notifications/unsubscribe/');
});

it('renders the Nidlo logo in the notification email header', function (): void {
    $user = User::factory()->create(['email' => 'logo@example.com']);
    $payload = app(NotificationEmailComposer::class)->compose(
        $user,
        NotificationType::OrderCreated,
        'New order',
        'Body copy.',
        [],
        null,
    );

    $frontendUrl = (string) config('app.frontend_url');
    expect($payload['html'])->toContain("{$frontendUrl}/brand/nidlo-icon-dark-128.png");
    expect($payload['html'])->toContain('alt="Nidlo"');
});
