<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Ends timed suspensions (the automatic 24 h suspension after three
 * warnings) once deactivated_until has passed. Suspensions without an end
 * date are lifted only by an admin.
 */
class LiftExpiredSuspensions extends Command
{
    protected $signature = 'users:lift-expired-suspensions';

    protected $description = 'Reactivate users whose timed suspension has ended';

    public function handle(): int
    {
        $lifted = User::query()
            ->whereNotNull('deactivated_at')
            ->whereNotNull('deactivated_until')
            ->where('deactivated_until', '<=', now())
            ->update(['deactivated_at' => null, 'deactivated_until' => null]);

        $this->info("Lifted {$lifted} expired suspension(s).");

        return self::SUCCESS;
    }
}
