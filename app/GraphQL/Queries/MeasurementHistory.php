<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Measurement;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final class MeasurementHistory
{
    /**
     * @param  array{measurementId: string}  $args
     */
    public function __invoke(mixed $root, array $args): Collection
    {
        $measurement = Measurement::findOrFail($args['measurementId']);

        if ($measurement->user_id !== Auth::id()) {
            throw ValidationException::withMessages([
                'measurementId' => ['You do not own this measurement profile.'],
            ]);
        }

        return $measurement->snapshots()->get();
    }
}
