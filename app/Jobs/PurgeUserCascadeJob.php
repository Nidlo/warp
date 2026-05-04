<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Right-to-be-forgotten cascade. Dispatched after the soft-delete from the
 * admin UI. Stub for now — actual cascade (Fitscan avatar DELETE, ImageKit
 * media purge, KYC document purge) lands when those clients exist as
 * Services. Until then, this job logs the intent so the audit trail
 * matches what's on disk + database.
 *
 * Idempotent via ShouldBeUnique on user_id.
 */
class PurgeUserCascadeJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly string $userId) {}

    public function uniqueId(): string
    {
        return $this->userId;
    }

    public function handle(): void
    {
        $user = User::withTrashed()->find($this->userId);

        if ($user === null) {
            Log::warning('PurgeUserCascadeJob: user not found', [
                'user_id' => $this->userId,
            ]);

            return;
        }

        Log::info('PurgeUserCascadeJob: cascade pending', [
            'user_id' => $user->id,
            'has_avatar' => $user->avatar_public_id !== null,
            'verification_docs' => $user->verificationDocuments()->count(),
            'measurements' => $user->measurements()->count(),
        ]);

        // TODO(BE-NIDLO-USER-PURGE): When FitscanClient lands, call
        //   $client->deleteAvatar($measurement->fitscan_avatar_id) per
        //   measurement. When ImageKit cleanup is wired beyond the orphan
        //   sweep, call $imagekit->delete($publicId) for avatar +
        //   verification documents. Until then, the daily orphan-cleanup
        //   cron picks up the trail.
    }
}
