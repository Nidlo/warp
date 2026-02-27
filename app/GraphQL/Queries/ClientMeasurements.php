<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\UnauthorizedException;

final readonly class ClientMeasurements
{
    /**
     * @param  array{clientId: string}  $args
     * @return \Illuminate\Database\Eloquent\Collection<int, \App\Models\Measurement>
     */
    public function __invoke(mixed $root, array $args)
    {
        /** @var User $designer */
        $designer = Auth::user();

        if ($designer->designerProfile === null) {
            throw new UnauthorizedException('Only designers can access client measurements.');
        }

        $clientId = $args['clientId'];

        // Auth: designer must have at least one order with this client
        $hasRelationship = Order::where('designer_id', $designer->id)
            ->where('client_id', $clientId)
            ->exists();

        if (! $hasRelationship) {
            throw new UnauthorizedException('You do not have an order relationship with this client.');
        }

        return User::findOrFail($clientId)
            ->measurements()
            ->orderByDesc('is_default')
            ->orderByDesc('created_at')
            ->get();
    }
}
