<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/**
 * Drop-in replacement for Sanctum's EnsureFrontendRequestsAreStateful that
 * respects the `SESSION_SAME_SITE` env var instead of force-overriding it
 * to `lax`.
 *
 * The vendor middleware hardcodes `session.same_site = 'lax'` inside its
 * `configureSecureCookieSessions()` hook. That breaks cross-scheme dev
 * setups (FE on http://app.test:3000 → BE on https://api.app.test) and
 * any cross-subdomain SPA where the env explicitly sets `none` — the
 * session cookie set on login won't be sent on the next fetch and every
 * subsequent authenticated query 401s. (See BE-NIDLO-AUTH — post-verify
 * MyNotificationPreferences / UnreadMessagesCount sudden-401 race.)
 *
 * We extend the vendor middleware and no-op the config override so the
 * value from `config/session.php` (driven by `SESSION_SAME_SITE`) wins.
 */
class StatefulFrontendRequests extends EnsureFrontendRequestsAreStateful
{
    /**
     * Vendor sets `session.http_only = true` and `session.same_site = 'lax'`
     * here. We deliberately do nothing — `config/session.php` is the
     * single source of truth for those values.
     */
    protected function configureSecureCookieSessions(): void
    {
        // intentionally empty — see class docblock
    }
}
