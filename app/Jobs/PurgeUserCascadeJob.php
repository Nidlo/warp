<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Services\Auth\AccountAnonymizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Right-to-be-forgotten: anonymises the account (see AccountAnonymizer).
 * Dispatched by the daily purge once the recovery window has passed, or
 * straight away when the user asks for immediate deletion.
 *
 * Idempotent: unique per user, and an anonymised account is skipped.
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

    public function handle(AccountAnonymizer $anonymizer): void
    {
        $user = User::withTrashed()->find($this->userId);

        if ($user === null) {
            Log::warning('PurgeUserCascadeJob: user not found', [
                'user_id' => $this->userId,
            ]);

            return;
        }

        $anonymizer->anonymize($user);
    }
}
