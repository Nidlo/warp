<?php

declare(strict_types=1);

namespace App\Services\Moderation;

use App\Enums\ReportCategory;
use App\Enums\ReportStatus;
use App\Models\AuditLog;
use App\Models\Message;
use App\Models\Report;
use App\Models\Review;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * AD-NIDLO-MOD-01..08 — Unified moderation surface. Coexists with the
 * existing `review_reports` table: that one is the per-user-per-review
 * dedup row used by the auto-hide threshold check; this service drives
 * the admin queue + manual hide / warn / suspend actions.
 *
 * Three-strikes rule: warnUser increments warning_count and auto-suspends
 * for 24h on the third warning. The auto-suspend writes a distinct audit
 * action key so cross-cutting reports can attribute the cause.
 */
class ModerationService
{
    private const AUTO_SUSPEND_THRESHOLD = 3;

    private const AUTO_SUSPEND_HOURS = 24;

    public function fileReport(
        Model $target,
        User $reporter,
        ReportCategory $category,
        string $reason,
    ): Report {
        $report = DB::transaction(fn (): Report => Report::create([
            'reporter_id' => $reporter->id,
            'target_type' => $target->getMorphClass(),
            'target_id' => $target->getKey(),
            'reason' => $reason,
            'category' => $category,
            'status' => ReportStatus::Open,
            'metadata' => [],
        ]));

        $this->log($reporter, 'report.filed', $report, [
            'target_type' => $report->target_type,
            'target_id' => $report->target_id,
            'category' => $category->value,
        ]);

        return $report;
    }

    public function hideMessage(Message $message, User $admin, string $reason): Message
    {
        DB::transaction(function () use ($message, $admin): void {
            $message->update([
                'is_hidden' => true,
                'hidden_at' => now(),
                'hidden_by' => $admin->id,
            ]);
        });

        $this->log($admin, 'message.hidden', $message, [
            'reason' => $reason,
        ]);

        return $message->fresh();
    }

    public function hideReview(Review $review, User $admin, string $reason): Review
    {
        // Reviews use hidden_at + hide_reason (not is_hidden boolean) — the
        // existing schema/scope from add_review_reporting migration.
        DB::transaction(function () use ($review, $reason): void {
            $review->update([
                'hidden_at' => now(),
                'hide_reason' => 'admin_action: '.substr($reason, 0, 25),
            ]);
        });

        $this->log($admin, 'review.hidden', $review, [
            'reason' => $reason,
        ]);

        return $review->fresh();
    }

    public function warnUser(User $user, User $admin, string $reason): User
    {
        $shouldAutoSuspend = false;
        $newCount = 0;

        DB::transaction(function () use ($user, &$shouldAutoSuspend, &$newCount): void {
            $user->increment('warning_count');
            $user->refresh();
            $newCount = (int) $user->warning_count;
            $shouldAutoSuspend = $newCount >= self::AUTO_SUSPEND_THRESHOLD;

            if ($shouldAutoSuspend) {
                $user->update([
                    'deactivated_at' => now(),
                    'deactivated_until' => now()->addHours(self::AUTO_SUSPEND_HOURS),
                ]);
            }
        });

        $this->log($admin, 'user.warned', $user, [
            'reason' => $reason,
            'new_warning_count' => $newCount,
        ]);

        if ($shouldAutoSuspend) {
            $this->log($admin, 'user.auto_suspended_3_warnings', $user, [
                'warning_count' => $newCount,
                'suspended_until' => now()->addHours(self::AUTO_SUSPEND_HOURS)->toIso8601String(),
            ]);
        }

        return $user->fresh();
    }

    public function suspendFromModeration(User $user, User $admin, string $reason): User
    {
        DB::transaction(function () use ($user): void {
            $user->update(['deactivated_at' => now()]);
        });

        // Distinct audit action so audit-log filters can split admin-direct
        // suspends from moderation-context suspends.
        $this->log($admin, 'user.suspended_via_moderation', $user, [
            'reason' => $reason,
        ]);

        return $user->fresh();
    }

    public function resolveReport(Report $report, User $admin, string $notes): Report
    {
        if (! $report->isOpen()) {
            throw new RuntimeException('Cannot resolve a non-open report.');
        }

        DB::transaction(function () use ($report, $admin, $notes): void {
            $report->update([
                'status' => ReportStatus::Resolved,
                'resolution_notes' => $notes,
                'resolved_at' => now(),
                'resolved_by' => $admin->id,
            ]);
        });

        $this->log($admin, 'report.resolved', $report, [
            'target_type' => $report->target_type,
            'target_id' => $report->target_id,
        ]);

        return $report->fresh();
    }

    public function dismissReport(Report $report, User $admin, string $reason): Report
    {
        if (! $report->isOpen()) {
            throw new RuntimeException('Cannot dismiss a non-open report.');
        }

        DB::transaction(function () use ($report, $admin, $reason): void {
            $report->update([
                'status' => ReportStatus::Dismissed,
                'resolution_notes' => $reason,
                'resolved_at' => now(),
                'resolved_by' => $admin->id,
            ]);
        });

        $this->log($admin, 'report.dismissed', $report, [
            'target_type' => $report->target_type,
            'target_id' => $report->target_id,
        ]);

        return $report->fresh();
    }

    /**
     * Audit-log under the supplied actor, falling back through Auth in case
     * the call originated from a session.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function log(User $actor, string $action, ?Model $subject, array $metadata): void
    {
        // Subject may have a non-UUID PK (e.g. Spatie Role bigint); audit_logs.subject_id
        // is uuid-typed, so only set it when the subject's key is a UUID-shaped string.
        $subjectId = $subject?->getKey();
        $subjectIdSafe = is_string($subjectId) && strlen($subjectId) >= 32 ? $subjectId : null;

        AuditLog::create([
            'actor_id' => Auth::id() ?? $actor->id,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subjectIdSafe,
            'metadata' => array_merge(
                $metadata,
                $subjectIdSafe === null && $subject !== null
                    ? ['subject_id_raw' => (string) $subjectId]
                    : [],
            ),
            'ip' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
