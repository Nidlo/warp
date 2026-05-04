<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\PurgeUserCascadeJob;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Hard-deletes users whose RTBF soft-delete is older than the recovery
 * window. Runs daily; the matching `Schedule::command()` lives in
 * `routes/console.php`. The cascade job (Fitscan + ImageKit cleanup)
 * is dispatched per user before the row is force-deleted so the audit
 * trail captures the intent even after the row is gone.
 *
 * Why a separate command rather than `User::forceDelete()` inline:
 * - GDPR contract: the recovery window is meaningful only if there's a
 *   real boundary at the end. The cron is that boundary.
 * - Frees up `users.phone` + `users.email` unique slots so a re-registering
 *   user (post-window) can create a fresh account.
 */
class PurgeSoftDeletedUsers extends Command
{
    protected $signature = 'users:purge-soft-deleted
                            {--days=30 : Soft-delete age in days at which users are hard-deleted}
                            {--dry-run : Show which users would be purged without deleting}';

    protected $description = 'Hard-delete users whose RTBF soft-delete is older than the recovery window';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        $dryRun = (bool) $this->option('dry-run');
        $threshold = now()->subDays($days);

        $candidates = User::onlyTrashed()
            ->where('deleted_at', '<', $threshold)
            ->get();

        if ($candidates->isEmpty()) {
            $this->info("No users older than {$days} days awaiting purge.");

            return self::SUCCESS;
        }

        $this->info("Found {$candidates->count()} user(s) past the {$days}-day recovery window.");

        if ($dryRun) {
            foreach ($candidates as $user) {
                $this->line("  would purge: {$user->id} (deleted {$user->deleted_at?->diffForHumans()})");
            }

            return self::SUCCESS;
        }

        $purged = 0;
        $failed = 0;

        foreach ($candidates as $user) {
            try {
                // Dispatch the cascade BEFORE force-delete so the job has
                // a row to introspect. ShouldBeUnique on user_id keeps it
                // idempotent if the cron runs twice on the same user.
                PurgeUserCascadeJob::dispatch($user->id);
                $user->forceDelete();
                $purged++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('users:purge-soft-deleted failed for one user', [
                    'user_id' => $user->id,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Purged {$purged} user(s).");

        if ($failed > 0) {
            $this->warn("Failed: {$failed}. See storage/logs/laravel.log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
