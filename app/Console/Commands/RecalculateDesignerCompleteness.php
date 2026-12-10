<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DesignerProfile;
use Illuminate\Console\Command;

class RecalculateDesignerCompleteness extends Command
{
    protected $signature = 'designer:recalculate-completeness
                            {--dry-run : Show updated scores without persisting}';

    protected $description = 'Recalculate and persist profile_completeness for all designer profiles';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $profiles = DesignerProfile::with('user')->get();

        if ($profiles->isEmpty()) {
            $this->info('No designer profiles found.');

            return self::SUCCESS;
        }

        $updated = 0;
        $unchanged = 0;

        foreach ($profiles as $profile) {
            $newScore = $profile->calculateCompleteness();

            if ($dryRun) {
                $this->line("  {$profile->id}: {$profile->profile_completeness} → {$newScore}");

                continue;
            }

            if ($newScore !== $profile->profile_completeness) {
                $profile->update(['profile_completeness' => $newScore]);
                $updated++;
            } else {
                $unchanged++;
            }
        }

        if ($dryRun) {
            $this->info("Dry run complete - {$profiles->count()} profile(s) inspected, nothing persisted.");

            return self::SUCCESS;
        }

        $this->info("Done - {$updated} updated, {$unchanged} already correct.");

        return self::SUCCESS;
    }
}
