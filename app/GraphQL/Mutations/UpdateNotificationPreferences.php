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

            // Stored per category: a type's switch sets its whole category.
            // Merge so channels this form does not show (the email opt-out
            // set from an unsubscribe link) are kept.
            $categoryKey = NotificationType::from($snakeKey)->category()->value;
            $currentPrefs[$categoryKey] = array_merge($currentPrefs[$categoryKey] ?? [], [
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
        $result = [];

        foreach (NotificationType::cases() as $type) {
            $result[lcfirst(str_replace('_', '', ucwords($type->value, '_')))] = [
                'push' => $user->wantsChannel($type->category(), 'push'),
                'sms' => $user->wantsChannel($type->category(), 'sms'),
            ];
        }

        return $result;
    }
}
