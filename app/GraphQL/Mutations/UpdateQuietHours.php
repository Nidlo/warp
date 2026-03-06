<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class UpdateQuietHours
{
    /**
     * @param  array{start?: ?string, end?: ?string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();

        $start = $args['start'] ?? null;
        $end = $args['end'] ?? null;

        // Both must be provided together, or both null to disable
        if (($start === null) !== ($end === null)) {
            throw ValidationException::withMessages([
                'start' => ['Both start and end times must be provided together, or both omitted to disable quiet hours.'],
            ]);
        }

        // Validate time format (HH:MM)
        if ($start !== null && ! preg_match('/^\d{2}:\d{2}$/', $start)) {
            throw ValidationException::withMessages([
                'start' => ['Start time must be in HH:MM format.'],
            ]);
        }

        if ($end !== null && ! preg_match('/^\d{2}:\d{2}$/', $end)) {
            throw ValidationException::withMessages([
                'end' => ['End time must be in HH:MM format.'],
            ]);
        }

        $user->update([
            'quiet_hours_start' => $start,
            'quiet_hours_end' => $end,
        ]);

        return true;
    }
}
