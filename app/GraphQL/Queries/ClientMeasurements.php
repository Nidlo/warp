<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;
use App\Services\Measurement\MeasurementAccessGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\UnauthorizedException;

final readonly class ClientMeasurements
{
    public function __construct(private MeasurementAccessGuard $guard) {}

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

        // Only clients who started an order with this designer have shared
        // their measurement profiles; an internal order the designer created
        // on their own does not count.
        if (! $this->guard->clientSharesMeasurementsWith($designer, $clientId)) {
            throw new UnauthorizedException('This client has not shared their measurements with you.');
        }

        return User::findOrFail($clientId)
            ->measurements()
            ->orderByDesc('is_default')
            ->orderByDesc('created_at')
            ->get();
    }
}
