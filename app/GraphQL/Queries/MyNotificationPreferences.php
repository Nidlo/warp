<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\NotificationType;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

final readonly class MyNotificationPreferences
{
    /**
     * @return array<string, mixed>
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $user */
        $user = Auth::user();
        $result = [];

        // Preferences are stored per category; each type shows its category's choice.
        foreach (NotificationType::cases() as $type) {
            $result[$this->toCamelCase($type->value)] = [
                'push' => $user->wantsChannel($type->category(), 'push'),
                'sms' => $user->wantsChannel($type->category(), 'sms'),
            ];
        }

        // Quiet-hours window (nullable). Format the `time` columns as `HH:MM`
        // so the FE can compare against `Date.now()` directly.
        $result['quietHoursStart'] = $user->quiet_hours_start
            ? substr((string) $user->quiet_hours_start, 0, 5)
            : null;
        $result['quietHoursEnd'] = $user->quiet_hours_end
            ? substr((string) $user->quiet_hours_end, 0, 5)
            : null;

        return $result;
    }

    private function toCamelCase(string $snakeCase): string
    {
        return lcfirst(str_replace('_', '', ucwords($snakeCase, '_')));
    }
}
