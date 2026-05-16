<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DesignerProfile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * One-off / safety repair for designer profiles that ended up with a
 * NULL slug (rows created via factory, seeder, or a raw insert that
 * bypassed Spatie's model events). A NULL slug makes the public
 * /designer/{slug} page 404 for that designer.
 *
 * DesignerProfile::ensureSlug() regenerates from the source (display
 * name -> full name -> `designer-{user-id-prefix}`), so this is just a
 * sweep that calls it on every offending row. Idempotent: rows that
 * already have a slug are skipped.
 */
class BackfillDesignerSlugs extends Command
{
    protected $signature = 'designers:backfill-slugs {--dry-run : List the affected profiles without writing.}';

    protected $description = 'Generate slugs for designer profiles whose slug is NULL so their public profile resolves.';

    public function handle(): int
    {
        $missing = DesignerProfile::query()->whereNull('slug')->get();
        $count = $missing->count();

        if ($count === 0) {
            $this->info('No designer profiles with a missing slug.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info("[dry-run] Would backfill {$count} designer profile slug(s).");

            return self::SUCCESS;
        }

        $filled = 0;
        foreach ($missing as $profile) {
            $profile->ensureSlug();
            if (filled($profile->slug)) {
                $filled++;
            }
        }

        Log::info("Backfilled {$filled} designer profile slug(s)", [
            'requested' => $count,
            'filled' => $filled,
        ]);

        $this->info("Backfilled {$filled} designer profile slug(s).");

        return self::SUCCESS;
    }
}
