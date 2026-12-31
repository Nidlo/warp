<?php

declare(strict_types=1);

namespace App\GraphQL\Directives;

use App\Enums\AtelierPermission;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderUpdate;
use App\Models\User;
use App\Services\Atelier\OrderVisibility;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\Type;
use Illuminate\Support\Facades\Auth;
use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Schema\Directives\BaseDirective;
use Nuwave\Lighthouse\Schema\Values\FieldValue;
use Nuwave\Lighthouse\Support\Contracts\FieldMiddleware;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class OrderVisibleDirective extends BaseDirective implements FieldMiddleware
{
    public static function definition(): string
    {
        return /** @lang GraphQL */ <<<'GRAPHQL'
"""
Hide an atelier order field from members whose role, or the order's own
setting, doesn't give them the permission. Hidden fields resolve to null,
or an empty list for list fields.
"""
directive @orderVisible(
  "The permission key, as in the AtelierPermission enum."
  permission: String!
) on FIELD_DEFINITION
GRAPHQL;
    }

    public function handleField(FieldValue $fieldValue): void
    {
        $permission = AtelierPermission::from($this->directiveArgValue('permission'));

        $fieldValue->wrapResolver(fn (callable $resolver): \Closure => function (mixed $root, array $args, GraphQLContext $context, ResolveInfo $info) use ($resolver, $permission) {
            $visibility = app(OrderVisibility::class);
            $order = match (true) {
                $root instanceof Order => $visibility->remember($root),
                $root instanceof OrderItem, $root instanceof OrderUpdate => $visibility->order((string) $root->order_id),
                default => null,
            };
            $viewer = Auth::user();

            if ($order instanceof Order && $viewer instanceof User && ! $visibility->allows($order, $viewer, $permission)) {
                return Type::getNullableType($info->returnType) instanceof ListOfType ? [] : null;
            }

            return $resolver($root, $args, $context, $info);
        });
    }
}
