<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\PurgeUserCascadeJob;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Anonymises users whose account deletion is older than the recovery
 * window. Runs daily; the schedule lives in `routes/console.php`.
 *
 * The cron is the boundary that makes the recovery window real. After it,
 * nothing identifies the person, and their phone and email are free for
 * a fresh account; their orders, payments and reviews remain for the
 * other party with a tombstone name.
 */
class PurgeSoftDeletedUsers extends Command
{
    protected $signature = 'users:purge-soft-deleted
                            {--days=30 : Soft-delete age in days at which users are hard-deleted}
                            {--dry-run : Show which users would be purged without deleting}';

    protected $description = 'Anonymise users whose account deletion is older than the recovery window';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        $dryRun = (bool) $this->option('dry-run');
        $threshold = now()->subDays($days);

        $candidates = User::onlyTrashed()
            ->whereNull('anonymized_at')
            ->where('deleted_at', '<', $threshold)
            ->get();

        if ($candidates->isEmpty()) {
            $this->info("No users older than {$days} days awaiting purge.");

            return self::SUCCESS;
        }

        $this->info("Found {$candidates->count()} user(s) past the {$days}-day recovery window.");

        if ($dryRun) {
            foreach ($candidates as $user) {
                $this->line("  would anonymise: {$user->id} (deleted {$user->deleted_at?->diffForHumans()})");
            }

            return self::SUCCESS;
        }

        $purged = 0;
        $failed = 0;

        foreach ($candidates as $user) {
            try {
                // Anonymise, never hard-delete: the other party's orders and
                // the money records must survive. Synchronous so the count
                // below is true.
                PurgeUserCascadeJob::dispatchSync($user->id);
                $purged++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('users:purge-soft-deleted failed for one user', [
                    'user_id' => $user->id,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Anonymised {$purged} user(s).");

        if ($failed > 0) {
            $this->warn("Failed: {$failed}. See storage/logs/laravel.log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
