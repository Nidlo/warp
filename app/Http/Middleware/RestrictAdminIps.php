<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits the admin panel to the addresses in ADMIN_ALLOWED_IPS (single
 * addresses or CIDR ranges, comma-separated). Unset means no limit, so the
 * panel stays reachable until ops sets the list.
 */
class RestrictAdminIps
{
    public function handle(Request $request, Closure $next): Response
    {
        $allowed = (array) config('admin.allowed_ips', []);

        if ($allowed !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowed)) {
            abort(404);
        }

        return $next($request);
    }
}
