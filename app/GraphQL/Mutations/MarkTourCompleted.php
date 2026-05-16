<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use GraphQL\Error\Error;

final readonly class MarkTourCompleted
{
    /**
     * Allowlist of recognised tour IDs. New tours must be added here AND
     * to the FE registry; rejecting unknown strings keeps `tour_progress`
     * tidy and makes the audit "which users completed tour X" reliable.
     */
    private const array TOUR_IDS = [
        'home',
        'newOrder',
        'orderDetail',
        'dashboard',
        'measurements',
        'profileEdit',
        'messages',
    ];

    private const array OUTCOMES = ['completed', 'skipped'];

    /**
     * @param  array{tour: string, outcome: string}  $args
     */
    public function __invoke(mixed $root, array $args): User
    {
        /** @var User $user */
        $user = auth()->user();

        $tour = $args['tour'];
        $outcome = $args['outcome'];

        if (! in_array($tour, self::TOUR_IDS, true)) {
            throw new Error("Unknown tour '{$tour}'.");
        }
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw new Error("Outcome must be 'completed' or 'skipped'.");
        }

        $progress = $user->tour_progress ?? [];
        $progress[$tour] = $outcome;
        $user->tour_progress = $progress;
        $user->save();

        return $user->refresh();
    }
}
