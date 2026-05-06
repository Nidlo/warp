<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Request;

/**
 * QA-AD-OPS-011 — Client-only maintenance mode. Stores a Redis flag the
 * PWA polls before rendering — so we can put up a "Nidlo is briefly
 * offline" banner during a coordinated deploy without 503'ing the admin
 * panel (which would happen with `php artisan down`). Admin tooling
 * stays reachable so an operator can flip the flag back off.
 *
 * Storage shape (one Redis key, JSON payload):
 *   {
 *     "active": true,
 *     "message": "Brief deploy in progress...",
 *     "since": "2026-05-06T12:34:56+00:00",
 *     "actor_id": "<uuid>"
 *   }
 *
 * Audit-logged on every transition.
 */
class MaintenanceModeService
{
    private const REDIS_KEY = 'system:maintenance_mode';

    /**
     * Default banner copy when an operator enables maintenance without
     * supplying a custom message.
     */
    private const DEFAULT_MESSAGE = 'Nidlo is briefly offline for a deploy. Back in a few minutes.';

    public function enable(?string $message = null, ?User $actor = null): void
    {
        $actorId = $actor?->getKey() ?? Auth::id();
        $payload = [
            'active' => true,
            'message' => $message !== null && trim($message) !== ''
                ? trim($message)
                : self::DEFAULT_MESSAGE,
            'since' => now()->toIso8601String(),
            'actor_id' => $actorId,
        ];

        Redis::set(self::REDIS_KEY, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $this->audit('system.maintenance_enabled', $actorId, [
            'message' => $payload['message'],
        ]);
    }

    public function disable(?User $actor = null): void
    {
        $actorId = $actor?->getKey() ?? Auth::id();
        $previous = $this->status();

        Redis::del(self::REDIS_KEY);

        $this->audit('system.maintenance_disabled', $actorId, [
            'previous_message' => $previous['message'] ?? null,
            'previous_since' => $previous['since'] ?? null,
        ]);
    }

    /**
     * @return array{active: bool, message: string|null, since: string|null}
     */
    public function status(): array
    {
        $raw = Redis::get(self::REDIS_KEY);
        if ($raw === null || $raw === false || $raw === '') {
            return ['active' => false, 'message' => null, 'since' => null];
        }

        $decoded = json_decode((string) $raw, true);
        if (! is_array($decoded) || ($decoded['active'] ?? false) !== true) {
            return ['active' => false, 'message' => null, 'since' => null];
        }

        return [
            'active' => true,
            'message' => isset($decoded['message']) ? (string) $decoded['message'] : self::DEFAULT_MESSAGE,
            'since' => isset($decoded['since']) ? (string) $decoded['since'] : null,
        ];
    }

    public function isActive(): bool
    {
        return $this->status()['active'];
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function audit(string $action, mixed $actorId, array $metadata): void
    {
        AuditLog::create([
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => null,
            'subject_id' => null,
            'metadata' => $metadata,
            'ip' => Request::ip(),
            'user_agent' => Request::userAgent(),
        ]);
    }
}
