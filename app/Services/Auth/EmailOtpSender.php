<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Services\Notification\MailProviderSettings;
use App\Services\Notification\ResendMailer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Throwable;

/**
 * Thin shim that turns a (recipient, code) pair into a rendered Nidlo
 * sign-in email and pushes it through ResendMailer. Mirrors the role
 * SmsService plays for the phone OTP path so OtpService stays
 * channel-agnostic - it asks the right sender to deliver and never
 * worries about transport details.
 *
 * Returns true on send-or-skip (no API key in dev/test counts as
 * "delivered" so the verify path still works locally) and false on a
 * real Resend failure. Callers surface a friendly error on false.
 */
class EmailOtpSender
{
    public function __construct(
        private readonly ResendMailer $mailer,
    ) {}

    public function send(string $toEmail, string $code): bool
    {
        try {
            $html = (string) View::make('emails.otp', [
                'code' => $code,
                'minutes' => intdiv((int) config('auth.otp.ttl'), 60),
            ])->render();

            $id = $this->mailer->send(
                toAddress: $toEmail,
                subject: 'Your Nidlo sign-in code',
                html: $html,
                category: 'otp',
            );

            // ResendMailer returns null on "no API key configured" (dev /
            // test) AND on a real failure. We distinguish in the caller
            // by tailing logs; from a flow perspective both are "user
            // probably won't see an email," so we keep the OTP record
            // alive in Redis and let them ask for a resend if needed.
            // For tests, the "no key" path is the expected branch and
            // the code is read out of Redis directly.
            return $id !== null || $this->resendNotConfigured();
        } catch (Throwable $e) {
            Log::warning('EmailOtpSender failed to render or send', [
                'error' => $e->getMessage(),
                'email_hash' => substr(hash('sha256', $toEmail), 0, 8),
            ]);

            return false;
        }
    }

    private function resendNotConfigured(): bool
    {
        return app(MailProviderSettings::class)->apiKey() === '';
    }
}
