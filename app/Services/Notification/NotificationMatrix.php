<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Enums\NotificationCategory;
use App\Enums\NotificationType;
use App\Models\User;
use App\Services\Messaging\Channels\ChannelRegistry;

/**
 * The user's notification choices as categories by channels, with whether
 * each channel can reach them at all.
 */
final class NotificationMatrix
{
    public function __construct(private readonly ChannelRegistry $channels) {}

    /**
     * @return array{rows: list<array<string, mixed>>, quietHoursStart: ?string, quietHoursEnd: ?string}
     */
    public function for(User $user): array
    {
        $available = $this->availability($user);

        return [
            'rows' => array_map(
                fn (NotificationCategory $category): array => $this->buildRow($user, $category, $available),
                $this->categoriesFor($user),
            ),
            'quietHoursStart' => $this->hourMinute($user->quiet_hours_start),
            'quietHoursEnd' => $this->hourMinute($user->quiet_hours_end),
        ];
    }

    /**
     * Team news only reaches people who can work on orders, so clients
     * never see its row.
     *
     * @return list<NotificationCategory>
     */
    private function categoriesFor(User $user): array
    {
        $onTeams = $user->designerProfile()->exists() || $user->ownedOrganizations()->exists();

        return array_values(array_filter(
            NotificationCategory::cases(),
            fn (NotificationCategory $category): bool => $category !== NotificationCategory::Team || $onTeams,
        ));
    }

    /** @return array<string, mixed> */
    public function row(User $user, NotificationCategory $category): array
    {
        return $this->buildRow($user, $category, $this->availability($user));
    }

    public function isAvailable(User $user, string $channel): bool
    {
        return $this->channels->get($channel)?->isAvailableFor($user) ?? false;
    }

    /** @return array<string, bool> */
    private function availability(User $user): array
    {
        $available = [];
        foreach (NotificationCategory::CHANNELS as $channel) {
            $available[$channel] = $this->isAvailable($user, $channel);
        }

        return $available;
    }

    /**
     * @param  array<string, bool>  $available
     * @return array<string, mixed>
     */
    private function buildRow(User $user, NotificationCategory $category, array $available): array
    {
        return [
            'category' => $category->value,
            'label' => $category->label(),
            'types' => array_values(array_map(
                fn (NotificationType $type): string => $type->value,
                array_filter(NotificationType::cases(), fn (NotificationType $type): bool => $type->category() === $category),
            )),
            'cells' => array_map(fn (string $channel): array => [
                'channel' => $channel,
                'enabled' => $user->wantsChannel($category, $channel),
                'available' => $available[$channel],
            ], NotificationCategory::CHANNELS),
        ];
    }

    private function hourMinute(mixed $time): ?string
    {
        return $time === null ? null : substr((string) $time, 0, 5);
    }
}
