<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Http\Middleware\ResolveActiveContext;
use App\Models\User;
use App\Services\Context\ActiveContext;
use App\Services\Context\ActiveContextResolver;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Auth;

final readonly class SwitchContext
{
    public const NOT_AVAILABLE = "You can't act as that profile yet";

    public function __construct(private ActiveContextResolver $resolver) {}

    /**
     * @param  array{kind: string, id?: string|null}  $args
     */
    public function __invoke(mixed $root, array $args): string
    {
        /** @var User $user */
        $user = Auth::user();
        $wanted = isset($args['id']) && $args['id'] !== '' ? $args['kind'].':'.$args['id'] : $args['kind'];

        $match = array_filter(
            $this->resolver->available($user),
            fn (ActiveContext $context): bool => $context->value() === $wanted,
        );

        if ($match === []) {
            throw new Error(str_contains($wanted, ':') ? ResolveActiveContext::NO_ACCESS : self::NOT_AVAILABLE);
        }

        if (request()->hasSession()) {
            request()->session()->put(ResolveActiveContext::SESSION_KEY, $wanted);
        }

        return $wanted;
    }
}
