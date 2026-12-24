<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;
use Sentry\Breadcrumb;

use function Sentry\addBreadcrumb;

/**
 * Mix into Filament Resources / Pages to get one-line audit logging.
 *
 * Usage:
 *   $this->logAdminAction('designer.approved', $designer, ['note' => 'docs verified']);
 */
trait LogsAdminActions
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    protected function logAdminAction(
        string $action,
        ?Model $subject = null,
        array $metadata = [],
        ?string $actorId = null,
    ): AuditLog {
        $log = AuditLog::create([
            'actor_id' => $actorId ?? Auth::guard('admin')->id() ?? Auth::id(),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'metadata' => $metadata,
            'ip' => Request::ip(),
            'user_agent' => Request::userAgent(),
        ]);

        // QA-AD-OPS-005 - Mirror every audit-log entry as a Sentry
        // breadcrumb so a same-request exception lands in Sentry with the
        // full admin-action context (who, what, against whom). Sentry's SDK
        // silently no-ops when SENTRY_LARAVEL_DSN is empty (dev), so this
        // is safe to call unconditionally.
        addBreadcrumb(
            category: 'admin.action',
            message: $action,
            metadata: [
                'actor_id' => $log->actor_id,
                'subject_type' => $log->subject_type,
                'subject_id' => $log->subject_id,
                ...$metadata,
            ],
            level: Breadcrumb::LEVEL_INFO,
            type: Breadcrumb::TYPE_USER,
        );

        return $log;
    }
}
