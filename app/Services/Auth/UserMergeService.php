<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use RuntimeException;

/**
 * QA-AD-USER-005 / BE-NIDLO-AUTH-05 — Merge two user accounts that ended
 * up referring to the same person (typical case: phone signup, then OAuth
 * with the same email creates a duplicate). Migrates data the loser
 * "owns" onto the winner, preserves the loser's audit/admin attribution,
 * and soft-deletes the loser.
 *
 * Refuses to merge when:
 *   - winner === loser
 *   - either user is already soft-deleted
 *   - both have a designer_profile (the operator must collapse manually)
 *   - both have a non-zero wallet balance (manual reconciliation needed)
 *
 * What is intentionally NOT moved (preserved on loser to keep the
 * historical record honest): audit_logs.actor_id, disputes.opened_by /
 * assigned_to, verification_documents.reviewed_by, messages.hidden_by,
 * orders.cancelled_by, order_updates.updated_by, dispute_evidence.uploaded_by,
 * external_payments.recorded_by / confirmed_by, platform_fee_overrides.set_by,
 * reports.reporter_id / resolved_by, review_reports.reporter_id. These are
 * "X did action Y" records whose attribution shouldn't silently rewrite.
 */
class UserMergeService
{
    /**
     * @return array<string, int>
     */
    public function merge(User $winner, User $loser): array
    {
        $this->guardAgainstUnsafeMerge($winner, $loser);

        return DB::transaction(function () use ($winner, $loser): array {
            $counts = [];
            $winnerId = $winner->getKey();
            $loserId = $loser->getKey();

            // 1:1 profiles — only move when the winner doesn't already have one.
            $counts['client_profile_moved'] = $this->moveOneToOne(
                'client_profiles', 'user_id', $winnerId, $loserId
            );
            $counts['designer_profile_moved'] = $this->moveOneToOne(
                'designer_profiles', 'user_id', $winnerId, $loserId
            );

            // 1:N data the loser "owns" — re-attribute outright.
            $counts['orders_as_client'] = $this->reattribute('orders', 'client_id', $winnerId, $loserId);
            $counts['orders_as_designer'] = $this->reattribute('orders', 'designer_id', $winnerId, $loserId);
            $counts['payments'] = $this->reattribute('payments', 'payer_id', $winnerId, $loserId);
            $counts['payouts'] = $this->reattribute('payouts', 'designer_id', $winnerId, $loserId);
            $counts['messages_sent'] = $this->reattribute('messages', 'sender_id', $winnerId, $loserId);
            $counts['conversations_as_client'] = $this->reattribute('conversations', 'client_id', $winnerId, $loserId);
            $counts['conversations_as_designer'] = $this->reattribute('conversations', 'designer_id', $winnerId, $loserId);
            $counts['measurements'] = $this->reattribute('measurements', 'user_id', $winnerId, $loserId);
            $counts['verification_documents'] = $this->reattribute('verification_documents', 'user_id', $winnerId, $loserId);
            $counts['wallet_accounts'] = $this->reattribute('wallet_accounts', 'user_id', $winnerId, $loserId);
            $counts['notifications'] = $this->reattribute('notifications', 'user_id', $winnerId, $loserId);
            $counts['reviews_given'] = $this->reattribute('reviews', 'reviewer_id', $winnerId, $loserId);
            $counts['reviews_received'] = $this->reattribute('reviews', 'designer_id', $winnerId, $loserId);
            $counts['organizations_owned'] = $this->reattribute('organizations', 'owner_id', $winnerId, $loserId);
            $counts['platform_fee_overrides'] = $this->reattribute('platform_fee_overrides', 'designer_id', $winnerId, $loserId);

            // organization_members has unique(organization_id, user_id) — drop
            // loser's row when winner is already a member of the same org.
            $counts['organization_members_dropped_dupes'] = (int) DB::table('organization_members')
                ->where('user_id', $loserId)
                ->whereIn('organization_id', function ($q) use ($winnerId): void {
                    $q->select('organization_id')
                        ->from('organization_members')
                        ->where('user_id', $winnerId);
                })
                ->delete();
            $counts['organization_members_moved'] = $this->reattribute('organization_members', 'user_id', $winnerId, $loserId);

            // Bavix wallet — sum balance into winner, then drop loser's wallet
            // so a duplicate (holder_type, holder_id, slug) row doesn't exist.
            $counts['wallet_balance_transferred'] = $this->mergeWallet($winner, $loser);

            // OAuth identity copy — only if winner lacks the field. Save the
            // loser FIRST (clearing the field) so the unique constraint on
            // users.google_id / users.apple_id is free when we save winner.
            $identityCopied = 0;
            if ($winner->google_id === null && $loser->google_id !== null) {
                $google = $loser->google_id;
                $loser->google_id = null;
                $loser->save();
                $winner->google_id = $google;
                $winner->save();
                $identityCopied++;
            }
            if ($winner->apple_id === null && $loser->apple_id !== null) {
                $apple = $loser->apple_id;
                $loser->apple_id = null;
                $loser->save();
                $winner->apple_id = $apple;
                $winner->save();
                $identityCopied++;
            }
            $counts['identity_fields_copied'] = $identityCopied;

            // Soft-delete the loser.
            $loser->delete();

            // Audit-log the whole operation.
            AuditLog::create([
                'actor_id' => Auth::id() ?? $winnerId,
                'action' => 'user.merged',
                'subject_type' => $winner->getMorphClass(),
                'subject_id' => $winnerId,
                'metadata' => [
                    'winner_id' => $winnerId,
                    'loser_id' => $loserId,
                    'counts' => $counts,
                ],
                'ip' => Request::ip(),
                'user_agent' => Request::userAgent(),
            ]);

            return $counts;
        });
    }

    private function guardAgainstUnsafeMerge(User $winner, User $loser): void
    {
        if ($winner->getKey() === $loser->getKey()) {
            throw new RuntimeException('Cannot merge a user into themselves.');
        }

        if ($winner->trashed() || $loser->trashed()) {
            throw new RuntimeException('Cannot merge with a soft-deleted user. Restore first.');
        }

        $winnerHasDesigner = $winner->designerProfile()->exists();
        $loserHasDesigner = $loser->designerProfile()->exists();
        if ($winnerHasDesigner && $loserHasDesigner) {
            throw new RuntimeException(
                'Both users have a designer_profile. Pick one to delete manually before merging — auto-collapse is unsafe.',
            );
        }

        // Bavix wallets: if both have positive balance, refuse so the operator
        // can do a manual reconciliation rather than auto-summing.
        $winnerBalance = (int) $winner->balanceInt;
        $loserBalance = (int) $loser->balanceInt;
        if ($winnerBalance > 0 && $loserBalance > 0) {
            throw new RuntimeException(
                "Both users have a non-zero wallet balance (winner={$winnerBalance}, loser={$loserBalance}). Reconcile manually before merging.",
            );
        }
    }

    private function reattribute(string $table, string $column, mixed $winnerId, mixed $loserId): int
    {
        return (int) DB::table($table)
            ->where($column, $loserId)
            ->update([$column => $winnerId]);
    }

    private function moveOneToOne(string $table, string $column, mixed $winnerId, mixed $loserId): int
    {
        $winnerHas = DB::table($table)->where($column, $winnerId)->exists();
        if ($winnerHas) {
            return 0; // Winner already has one; leave loser's row stranded for the soft-delete cascade.
        }

        return $this->reattribute($table, $column, $winnerId, $loserId);
    }

    private function mergeWallet(User $winner, User $loser): int
    {
        $loserBalance = (int) $loser->balanceInt;
        if ($loserBalance > 0) {
            // deposit() goes through Bavix's transaction layer so the audit
            // trail records the merge as a normal credit on the winner.
            $winner->deposit($loserBalance, ['source' => 'user_merge', 'loser_id' => $loser->getKey()]);
        }

        // Drop the loser's wallet row so the unique (holder_type, holder_id,
        // slug) constraint isn't violated by any later re-attribution.
        $deleted = DB::table('wallets')
            ->where('holder_type', $loser->getMorphClass())
            ->where('holder_id', $loser->getKey())
            ->delete();

        return (int) $deleted;
    }
}
