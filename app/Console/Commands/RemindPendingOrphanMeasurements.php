<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Measurement;
use App\Services\Sms\SmsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Pre-expiration reminder SMS. Walks unclaimed pending measurements that
 * are within `reminder_lead_days` of the retention cutoff and texts the
 * parked phone "your measurements will expire on $date - sign up to keep
 * them."
 *
 * Idempotent per phone via `pending_reminder_sent_at`: after a successful
 * send for phone P, EVERY pending measurement for P is marked, so
 * tomorrow's run skips them. A phone parks fresh measurements later? The
 * new rows have a null reminder stamp and will reach this command in
 * their own window - fresh window, fresh reminder.
 *
 * Skips the SMS path entirely (but still no-ops cleanly) when
 * `reminder_lead_days` is 0 or `auto_invite_enabled` is false (we use
 * the same gate so disabling outreach kills both touchpoints).
 */
class RemindPendingOrphanMeasurements extends Command
{
    protected $signature = 'measurements:remind-pending-orphans
        {--lead= : Override the reminder lead (days before reap). Defaults to config(measurements.reminder_lead_days).}
        {--dry-run : Report which phones would be reminded without sending.}';

    protected $description = 'SMS walk-in phones whose parked measurements are about to expire (default 15 days before reap).';

    public function __construct(
        private readonly SmsService $sms,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if (! config('measurements.auto_invite_enabled', true)) {
            $this->info('Outreach disabled (measurements.auto_invite_enabled=false).');

            return self::SUCCESS;
        }

        $retentionDays = (int) config('measurements.orphan_retention_days', 90);
        $lead = (int) ($this->option('lead') ?? config('measurements.reminder_lead_days', 15));

        if ($lead < 1) {
            $this->info('Reminder lead is 0 - feature disabled.');

            return self::SUCCESS;
        }

        if ($lead >= $retentionDays) {
            $this->error("Reminder lead ({$lead}d) must be less than retention window ({$retentionDays}d).");

            return self::INVALID;
        }

        // Window for a row to be "approaching expiration":
        //   created_at <= now - (retention - lead)    ← old enough to remind
        //   created_at >  now - retention             ← not yet past the reap line
        $remindFromAge = $retentionDays - $lead;
        $upperBoundAge = now()->subDays($remindFromAge); // older than this
        $lowerBoundAge = now()->subDays($retentionDays); // but younger than this

        $dryRun = (bool) $this->option('dry-run');

        // One row per unique phone - anyone parking 3 measurements for the
        // same walk-in gets ONE reminder, not three. We take the oldest
        // row so the computed "expires on" date is the earliest reap point
        // for that phone (most urgent).
        $phones = Measurement::query()
            ->pending()
            ->whereNull('pending_reminder_sent_at')
            ->where('created_at', '<=', $upperBoundAge)
            ->where('created_at', '>', $lowerBoundAge)
            ->orderBy('created_at')
            ->get()
            ->groupBy('pending_client_phone')
            ->map(fn ($rows) => $rows->first());

        if ($phones->isEmpty()) {
            $this->info('No pending orphan measurements within the reminder window.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->info("[dry-run] Would remind {$phones->count()} phone(s).");

            return self::SUCCESS;
        }

        $reminded = 0;
        foreach ($phones as $phone => $oldest) {
            $expiresOn = $oldest->created_at->copy()->addDays($retentionDays)->toFormattedDateString();
            $message = $this->composeMessage($expiresOn);

            $sent = $this->sms->send((string) $phone, $message);

            if (! $sent) {
                Log::warning('Failed to send orphan-reminder SMS', [
                    'phone' => substr((string) $phone, 0, -4).'****',
                ]);

                continue;
            }

            // Stamp EVERY pending row for this phone so a future run
            // doesn't re-fire. Bulk update - no per-row save chatter.
            Measurement::query()
                ->pending()
                ->where('pending_client_phone', $phone)
                ->update(['pending_reminder_sent_at' => now()]);

            $reminded++;
        }

        Log::info("Reminded {$reminded} pending-orphan phone(s) of approaching expiration", [
            'count' => $reminded,
            'lead_days' => $lead,
            'retention_days' => $retentionDays,
        ]);

        $this->info("Reminded {$reminded} phone(s).");

        return self::SUCCESS;
    }

    private function composeMessage(string $expiresOn): string
    {
        $signupUrl = rtrim((string) config('app.frontend_url'), '/').'/auth/phone';

        return "Nidlo: a designer saved measurements for you that will expire on {$expiresOn}. Sign up at {$signupUrl} to keep them.";
    }
}
