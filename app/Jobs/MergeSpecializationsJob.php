<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Specialization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * QA-AD-LOOKUP-005 - Merges duplicate specializations. Rewrites every
 * `designer_profiles.specializations` JSONB array to use the winner name
 * (deduplicating if both were already present), then hard-deletes the loser
 * Specialization row. Audit-logged with profile-update count.
 *
 * Idempotent via ShouldBeUnique on `winner_id:loser_id` (5min) - re-dispatch
 * during the lock window is a silent no-op. Once the loser row is gone, a
 * later re-dispatch with the same pair finds nothing to do and exits early.
 */
class MergeSpecializationsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $winnerId,
        public readonly string $loserId,
        public readonly string $actorId,
    ) {}

    public function uniqueId(): string
    {
        return $this->winnerId.':'.$this->loserId;
    }

    public function handle(): void
    {
        $winner = Specialization::query()->find($this->winnerId);
        $loser = Specialization::query()->find($this->loserId);

        if ($winner === null) {
            Log::warning('MergeSpecializationsJob: winner not found', ['winner_id' => $this->winnerId]);

            return;
        }

        if ($loser === null) {
            // Already merged in a prior run; idempotent no-op.
            return;
        }

        if ($winner->id === $loser->id) {
            Log::warning('MergeSpecializationsJob: winner == loser, skipping', ['id' => $winner->id]);

            return;
        }

        $loserName = (string) $loser->name;
        $winnerName = (string) $winner->name;
        $profilesUpdated = 0;

        DB::transaction(function () use ($winnerName, $loserName, $loser, &$profilesUpdated): void {
            // Find every designer_profile whose JSONB array contains the loser name.
            // PostgreSQL's `?` operator matches a top-level key/element on a JSONB
            // array of strings.
            // Eager-load `user` because Spatie sluggable's getSlugOptions
            // closure reads `$model->user?->full_name` to regenerate the
            // slug on update - without `with('user')` each loop iteration
            // triggers an N+1 (and now a LazyLoadingViolationException
            // with Model::preventLazyLoading enabled in non-prod).
            $profiles = DesignerProfile::query()
                ->whereJsonContains('specializations', $loserName)
                ->with('user')
                ->get();

            foreach ($profiles as $profile) {
                $arr = is_array($profile->specializations) ? $profile->specializations : [];
                // Replace loser → winner, dedupe.
                $rewritten = array_values(array_unique(array_map(
                    fn (string $name) => $name === $loserName ? $winnerName : $name,
                    $arr,
                )));

                if ($rewritten !== $arr) {
                    $profile->update(['specializations' => $rewritten]);
                    $profilesUpdated++;
                }
            }

            $loser->delete();
        });

        AuditLog::create([
            'actor_id' => $this->actorId,
            'action' => 'specialization.merged',
            'subject_type' => Specialization::class,
            'subject_id' => $winner->id,
            'metadata' => [
                'winner' => ['id' => $winner->id, 'name' => $winnerName],
                'loser' => ['id' => $this->loserId, 'name' => $loserName],
                'profiles_updated' => $profilesUpdated,
            ],
            'ip' => null,
            'user_agent' => 'job:MergeSpecializationsJob',
        ]);
    }
}
