<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Context\ActiveContext;
use App\Services\Context\ActiveContextResolver;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the signed-in user's active context from the X-Nidlo-Context
 * header, else from the session, and binds it for the request. A forged
 * or revoked atelier context clears the stored context and answers with
 * a GraphQL error, so no field resolves against it.
 */
class ResolveActiveContext
{
    public const HEADER = 'X-Nidlo-Context';

    public const SESSION_KEY = 'active_context';

    public const NO_ACCESS = 'You no longer have access to this atelier';

    public function __construct(private readonly ActiveContextResolver $resolver) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        $requested = $request->header(self::HEADER) ?? ($request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null);
        $context = $this->resolver->resolve($user, is_string($requested) ? $requested : null);

        if ($context === null) {
            if ($request->hasSession()) {
                $request->session()->forget(self::SESSION_KEY);
            }

            return new JsonResponse([
                'errors' => [[
                    'message' => self::NO_ACCESS,
                    'extensions' => ['code' => 'ATELIER_ACCESS_REVOKED'],
                ]],
            ]);
        }

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $context->value());
        }

        app()->instance(ActiveContext::class, $context);

        return $next($request);
    }
}
