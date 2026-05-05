<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * QA-AD-OPS-008 — Defense-in-depth headers for the Filament admin panel.
 *
 * frame-ancestors 'none' is the modern equivalent of X-Frame-Options DENY;
 * keep both for compatibility with older browsers + scanners that grep for
 * the legacy header. CSP keeps 'unsafe-inline' + 'unsafe-eval' on script-src
 * because Filament 3 leans on Alpine.js + Livewire which inline both
 * directives. Strict-CSP-with-nonces is Phase 12c work — it requires per-
 * render nonce wiring through Filament, Livewire, and Alpine.
 *
 * ImageKit is the only third-party origin allowed for img-src (`ik.imagekit.io`)
 * since portfolio thumbs render in the panel.
 */
class AdminSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Content-Security-Policy', $this->csp());

        return $response;
    }

    private function csp(): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: https://ik.imagekit.io",
            "font-src 'self' data:",
            "connect-src 'self'",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ]);
    }
}
