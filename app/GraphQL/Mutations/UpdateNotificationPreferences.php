<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\NotificationType;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

final readonly class UpdateNotificationPreferences
{
    /**
     * @param  array{input: array<string, array{push: bool, sms: bool}>}  $args
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $user */
        $user = Auth::user();

        $input = $args['input'];
        $currentPrefs = $user->notification_preferences ?? [];

        // Map camelCase input keys to snake_case storage keys
        $keyMap = [
            'orderCreated' => 'order_created',
            'orderStatusChanged' => 'order_status_changed',
            'messageReceived' => 'message_received',
            'paymentReceived' => 'payment_received',
            'paymentConfirmed' => 'payment_confirmed',
            'reviewReceived' => 'review_received',
            'payoutProcessed' => 'payout_processed',
            'externalPaymentRecorded' => 'external_payment_recorded',
        ];

        foreach ($input as $camelKey => $channels) {
            $snakeKey = $keyMap[$camelKey] ?? null;
            if ($snakeKey === null || $channels === null) {
                continue;
            }

            // Merge so channels this form does not show (the email opt-out
            // set from an unsubscribe link) are kept.
            $currentPrefs[$snakeKey] = array_merge($currentPrefs[$snakeKey] ?? [], [
                'push' => (bool) $channels['push'],
                'sms' => (bool) $channels['sms'],
            ]);
        }

        $user->update(['notification_preferences' => $currentPrefs]);

        // Return the merged preferences (same logic as the query)
        return $this->resolvePreferences($user);
    }

    private function resolvePreferences(User $user): array
    {
        $prefs = $user->notification_preferences ?? [];
        $result = [];

        foreach (NotificationType::cases() as $type) {
            $typeKey = $type->value;
            $defaults = $type->defaultChannels();

            $result[lcfirst(str_replace('_', '', ucwords($typeKey, '_')))] = [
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
}
