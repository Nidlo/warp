<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\User;
use App\Models\WalletAccount;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;

/**
 * AD-NIDLO-FRAUD-01 / QA-AD-MOD-009 — Surfaces top-20 risk-flagged users.
 *
 * Score weighting (per-signal points summed):
 *   - failed payments in last 7d                  → 1× count
 *   - refund rate >= 0.5 with >= 2 payments in 7d → 10× rate
 *   - distinct wallets added in last 7d > 1       → 3× count
 *   - 2+ user.unsuspended audit_logs in last 30d  → 5× count
 *
 * Visible to admins with payment.view OR user.view (skipped for moderator).
 */
class FraudSignalsWidget extends Widget
{
    protected static string $view = 'filament.widgets.fraud-signals';

    protected static ?int $sort = 10;

    protected int|string|array $columnSpan = 'full';

    public function getHeading(): string|Htmlable|null
    {
        return 'Fraud signals (last 7d)';
    }

    public static function canView(): bool
    {
        return Auth::user()?->canAny(['payment.view', 'user.view']) === true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRows(): array
    {
        $since7d = now()->subDays(7);
        $since30d = now()->subDays(30);

        // 1) failed payments per payer (last 7d)
        $failedByUser = Payment::query()
            ->where('status', PaymentStatus::Failed->value)
            ->where('created_at', '>=', $since7d)
            ->selectRaw('payer_id, count(*) as failed_count')
            ->groupBy('payer_id')
            ->pluck('failed_count', 'payer_id');

        // 2) refund rate per payer where total >= 2 (last 7d)
        $paymentTotalsByUser = Payment::query()
            ->where('created_at', '>=', $since7d)
            ->selectRaw('payer_id, count(*) as total, sum(case when status = ? then 1 else 0 end) as refunded', [PaymentStatus::Refunded->value])
            ->groupBy('payer_id')
            ->get()
            ->keyBy('payer_id');

        // 3) wallets added in last 7d, per user
        $walletsByUser = WalletAccount::query()
            ->where('created_at', '>=', $since7d)
            ->selectRaw('user_id, count(*) as added')
            ->groupBy('user_id')
            ->pluck('added', 'user_id');

        // 4) user.unsuspended audit log entries per subject in last 30d
        $unsuspendsByUser = AuditLog::query()
            ->where('action', 'user.unsuspended')
            ->where('created_at', '>=', $since30d)
            ->selectRaw('subject_id, count(*) as unsuspends')
            ->groupBy('subject_id')
            ->pluck('unsuspends', 'subject_id');

        $userIds = collect()
            ->merge($failedByUser->keys())
            ->merge($paymentTotalsByUser->keys())
            ->merge($walletsByUser->keys())
            ->merge($unsuspendsByUser->keys())
            ->filter()
            ->unique();

        if ($userIds->isEmpty()) {
            return [];
        }

        $users = User::query()->whereIn('id', $userIds)->get()->keyBy('id');

        $rows = [];
        foreach ($userIds as $uid) {
            $user = $users->get($uid);
            if ($user === null) {
                continue;
            }

            $failed = (int) ($failedByUser[$uid] ?? 0);

            $totals = $paymentTotalsByUser->get($uid);
            $total = $totals !== null ? (int) $totals->total : 0;
            $refunded = $totals !== null ? (int) $totals->refunded : 0;
            $refundRate = $total >= 2 ? round($refunded / $total, 2) : 0.0;
            $refundQualifies = $refundRate >= 0.5;

            $wallets = (int) ($walletsByUser[$uid] ?? 0);
            $walletsQualifies = $wallets > 1;

            $unsuspends = (int) ($unsuspendsByUser[$uid] ?? 0);
            $unsuspendsQualifies = $unsuspends >= 2;

            $score = $failed
                + ($refundQualifies ? (int) round($refundRate * 10) : 0)
                + ($walletsQualifies ? $wallets * 3 : 0)
                + ($unsuspendsQualifies ? $unsuspends * 5 : 0);

            if ($score < 1) {
                continue;
            }

            $rows[] = [
                'user_id' => (string) $user->id,
                'name' => $user->full_name ?? $user->email ?? $user->phone ?? substr((string) $user->id, 0, 8),
                'score' => $score,
                'failed_payments' => $failed,
                'refund_rate' => $refundQualifies ? $refundRate : null,
                'wallets_added_7d' => $wallets,
                'unsuspends_30d' => $unsuspends,
            ];
        }

        usort($rows, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($rows, 0, 20);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return ['rows' => $this->getRows()];
    }

    public static function scoreColor(int $score): string
    {
        return match (true) {
            $score >= 10 => 'danger',
            $score >= 5 => 'warning',
            $score >= 2 => 'gray',
            default => 'gray',
        };
    }
}
