<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Support\Facades\Request;

/**
 * QA-AD-AUTH-009 - Audit-logs admin password-reset events. Filament fires
 * the framework events `PasswordResetLinkSent` (when the reset email is
 * dispatched) and `PasswordReset` (when the user submits a new password).
 * Both events also fire for non-admin password resets on other guards /
 * panels - each handler filters to admin roles before writing.
 *
 * Auto-discovered via Laravel's typed-handle event-listener discovery -
 * which uses ReflectionNamedType (NOT ReflectionUnionType), so each event
 * needs its own typed method.
 */
class LogAdminPasswordResetEvents
{
    public function handlePasswordResetLinkSent(PasswordResetLinkSent $event): void
    {
        $this->log($event->user, 'admin.password_reset_requested');
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        $this->log($event->user, 'admin.password_reset_completed');
    }

    private function log(mixed $user, string $action): void
    {
        if (! $user instanceof User) {
            return;
        }

        if (! $user->hasRole(['super-admin', 'support', 'finance', 'moderator'])) {
            return;
        }

        AuditLog::create([
            // No session actor on the request page (admin is unauthenticated
            // when requesting / completing a reset). Self-attest via the
            // target user's id; audit_logs.actor_id is NOT NULL.
            'actor_id' => $user->getKey(),
            'action' => $action,
            'subject_type' => $user->getMorphClass(),
            'subject_id' => $user->getKey(),
            'metadata' => [
                'email' => $user->email,
            ],
            'ip' => Request::ip(),
            'user_agent' => Request::userAgent(),
        ]);
    }
}
