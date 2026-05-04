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
        $prefs = $user->notification_preferences ?? [];

        $result = [];

        foreach (NotificationType::cases() as $type) {
            $typeKey = $type->value;
            $defaults = $type->defaultChannels();

            $result[$this->toCamelCase($typeKey)] = [
                'push' => isset($prefs[$typeKey]['push'])
                    ? (bool) $prefs[$typeKey]['push']
                    : in_array('push', $defaults, true),
                'sms' => isset($prefs[$typeKey]['sms'])
                    ? (bool) $prefs[$typeKey]['sms']
                    : in_array('sms', $defaults, true),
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
