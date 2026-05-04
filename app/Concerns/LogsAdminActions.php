<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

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
    ): AuditLog {
        return AuditLog::create([
            'actor_id' => Auth::id(),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'metadata' => $metadata,
            'ip' => Request::ip(),
            'user_agent' => Request::userAgent(),
        ]);
    }
}
