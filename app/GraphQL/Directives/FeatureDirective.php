<?php

declare(strict_types=1);

namespace App\GraphQL\Directives;

use App\Enums\FeatureKey;
use App\Models\Organization;
use App\Services\FeatureSwitches;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Auth;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Schema\Directives\BaseDirective;
use Nuwave\Lighthouse\Schema\Values\FieldValue;
use Nuwave\Lighthouse\Support\Contracts\FieldMiddleware;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class FeatureDirective extends BaseDirective implements FieldMiddleware
{
    public const UNAVAILABLE = "This feature isn't available yet";

    public static function definition(): string
    {
        return /** @lang GraphQL */ <<<'GRAPHQL'
"""
Refuse the field unless the feature switch is on for the caller, or for
the atelier whose id is passed in the argument named by `atelierArg`.
"""
directive @feature(
  "The feature key, as in the FeatureKey enum."
  key: String!

  "Name of the argument that holds the atelier id, when the field acts on one."
  atelierArg: String
) on FIELD_DEFINITION
GRAPHQL;
    }

    public function handleField(FieldValue $fieldValue): void
    {
        $feature = FeatureKey::from($this->directiveArgValue('key'));
        $atelierArg = $this->directiveArgValue('atelierArg');

        $fieldValue->wrapResolver(fn (callable $resolver): \Closure => function (mixed $root, array $args, GraphQLContext $context, ResolveInfo $info) use ($resolver, $feature, $atelierArg) {
            $atelierId = $atelierArg !== null ? ($args[$atelierArg] ?? null) : null;
            $organization = is_string($atelierId) ? Organization::query()->find($atelierId) : null;

            if (! app(FeatureSwitches::class)->isOn($feature, Auth::user(), $organization)) {
                throw new Error(self::UNAVAILABLE);
            }

            return $resolver($root, $args, $context, $info);
        });
    }
}
