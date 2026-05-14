<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\PendingMeasurementCreated;
use App\Models\Measurement;
use App\Services\Sms\SmsService;
use Illuminate\Support\Facades\Log;

/**
 * Auto-invite SMS at park time. When a designer creates a walk-in
 * measurement, text the parked phone a claim link so the walk-in knows
 * their record exists and how to sign up.
 *
 * Phone-level dedupe: if any other pending measurement for the same
 * phone already has `pending_invite_sent_at` set within the
 * `invite_dedupe_hours` window, skip the SMS for THIS measurement but
 * still stamp the column so future logic stays consistent. This way a
 * designer creating 3 measurements back-to-back for one walk-in only
 * sends 1 SMS.
 *
 * Disabled wholesale via `measurements.auto_invite_enabled=false` — the
 * default flips to false in `phpunit.xml` testing config so the test
 * suite doesn't fire SMS unless explicitly opted in.
 */
class SendPendingMeasurementInviteSms
{
    public function __construct(
        private readonly SmsService $sms,
    ) {}

    public function handle(PendingMeasurementCreated $event): void
    {
        if (! config('measurements.auto_invite_enabled', true)) {
            return;
        }

        $measurement = $event->measurement;
        $phone = $measurement->pending_client_phone;

        if ($phone === null || $phone === '') {
            return;
        }

        $dedupeHours = (int) config('measurements.invite_dedupe_hours', 24);
        $dedupeCutoff = now()->subHours(max(1, $dedupeHours));

        $alreadyInvited = Measurement::query()
            ->pending()
            ->where('pending_client_phone', $phone)
            ->whereKeyNot($measurement->id)
            ->where('pending_invite_sent_at', '>=', $dedupeCutoff)
            ->exists();

        // Always stamp the row so the audit trail is honest: "this row's
        // existence is what triggered the (possibly suppressed) invite".
        $measurement->forceFill(['pending_invite_sent_at' => now()])->save();

        if ($alreadyInvited) {
            Log::info('Skipped auto-invite SMS — phone already invited within dedupe window', [
                'measurement_id' => $measurement->id,
                'phone' => substr($phone, 0, -4).'****',
                'dedupe_hours' => $dedupeHours,
            ]);

            return;
        }

        $sent = $this->sms->send($phone, $this->composeMessage());

        Log::info('Dispatched auto-invite SMS for parked measurement', [
            'measurement_id' => $measurement->id,
            'phone' => substr($phone, 0, -4).'****',
            'sent' => $sent,
        ]);
    }

    private function composeMessage(): string
    {
        $signupUrl = rtrim((string) config('app.frontend_url'), '/').'/auth/phone';

        return "A designer just saved a measurement for you on Nidlo. Sign up at {$signupUrl} to keep it — it will expire if unclaimed.";
    }
}
