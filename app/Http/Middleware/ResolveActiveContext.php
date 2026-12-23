<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\ContextKind;
use App\Enums\FeatureKey;
use App\Models\Organization;
use App\Models\User;
use App\Services\Context\ActiveContext;
use App\Services\FeatureSwitches;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the signed-in user's active context from the X-Nidlo-Context
 * header, else from the session, and binds it for the request. A client
 * or designer context the user has no profile for falls back to their
 * default. An atelier context is only accepted after the membership
 * check; a forged or revoked one clears the stored context and answers
 * with a GraphQL error, so no field resolves against it.
 */
class ResolveActiveContext
{
    public const HEADER = 'X-Nidlo-Context';

    public const SESSION_KEY = 'active_context';

    public const NO_ACCESS = 'You no longer have access to this atelier';

    public function __construct(private readonly FeatureSwitches $switches) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        $requested = $request->header(self::HEADER) ?? ($request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null);
        $context = $this->resolve($user, is_string($requested) ? $requested : null);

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

    /** Null means an atelier context the user may not act in. */
    private function resolve(User $user, ?string $requested): ?ActiveContext
    {
        if ($requested !== null && str_starts_with($requested, ContextKind::Atelier->value.':')) {
            $atelier = $this->atelierFor($user, Str::after($requested, ':'));

            return $atelier !== null ? new ActiveContext(ContextKind::Atelier, $atelier) : null;
        }

        return match ($requested) {
            ContextKind::Client->value => $user->clientProfile !== null
                ? new ActiveContext(ContextKind::Client)
                : $this->defaultFor($user),
            ContextKind::Designer->value => $user->designerProfile !== null
                ? new ActiveContext(ContextKind::Designer)
                : $this->defaultFor($user),
            default => $this->defaultFor($user),
        };
    }

    private function atelierFor(User $user, string $id): ?Organization
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $atelier = Organization::query()
            ->whereKey($id)
            ->where(fn ($query) => $query
                ->where('owner_id', $user->id)
                ->orWhereHas('members', fn ($members) => $members->where('user_id', $user->id)))
            ->first();

        return $atelier !== null && $this->switches->isOn(FeatureKey::Ateliers, $user, $atelier)
            ? $atelier
            : null;
    }

    private function defaultFor(User $user): ActiveContext
    {
        return new ActiveContext($user->designerProfile !== null ? ContextKind::Designer : ContextKind::Client);
    }
}
