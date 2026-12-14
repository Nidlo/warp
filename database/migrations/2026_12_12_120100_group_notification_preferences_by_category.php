<?php

use App\Enums\NotificationCategory;
use App\Enums\NotificationType;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;

/**
 * Notification preferences move from one entry per notification type to
 * one entry per category: {type: {push, sms, email}} becomes
 * {category: {push, sms, email}}. A channel switched off for any type in a
 * category stays off for the category, so an email unsubscribe is kept.
 * Rolling back copies each category's choices to every type in it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rewrite(function (array $prefs): array {
            $byCategory = [];

            foreach ($prefs as $key => $channels) {
                $type = NotificationType::tryFrom((string) $key);
                if ($type === null || ! is_array($channels)) {
                    if (NotificationCategory::tryFrom((string) $key) !== null && is_array($channels)) {
                        $byCategory[$key] = array_merge($byCategory[$key] ?? [], $channels);
                    }

                    continue;
                }

                $category = $type->category()->value;
                foreach ($channels as $channel => $enabled) {
                    $current = $byCategory[$category][$channel] ?? null;
                    $byCategory[$category][$channel] = $current === false ? false : (bool) $enabled;
                }
            }

            return $byCategory;
        });
    }

    public function down(): void
    {
        $this->rewrite(function (array $prefs): array {
            $byType = [];

            foreach (NotificationType::cases() as $type) {
                $channels = $prefs[$type->category()->value] ?? null;
                if (is_array($channels)) {
                    $byType[$type->value] = array_intersect_key($channels, array_flip(['push', 'sms', 'email']));
                }
            }

            return $byType;
        });
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $transform
     */
    private function rewrite(callable $transform): void
    {
        User::withTrashed()
            ->whereNotNull('notification_preferences')
            ->select(['id', 'notification_preferences'])
            ->chunkById(500, function ($users) use ($transform): void {
                foreach ($users as $user) {
                    $prefs = $user->notification_preferences;
                    if (! is_array($prefs) || $prefs === []) {
                        continue;
                    }

                    $user->forceFill(['notification_preferences' => $transform($prefs)])->saveQuietly();
                }
            });
    }
};
