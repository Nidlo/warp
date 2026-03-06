<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\NotificationType;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

final readonly class MyNotificationPreferences
{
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

        return $result;
    }

    private function toCamelCase(string $snakeCase): string
    {
        return lcfirst(str_replace('_', '', ucwords($snakeCase, '_')));
    }
}
