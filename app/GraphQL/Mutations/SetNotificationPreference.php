<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\ConsentSource;
use App\Enums\NotificationCategory;
use App\Models\User;
use App\Services\Messaging\ConsentRecorder;
use App\Services\Notification\NotificationMatrix;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final readonly class SetNotificationPreference
{
    public function __construct(
        private NotificationMatrix $matrix,
        private ConsentRecorder $consents,
    ) {}

    /**
     * Turns one category on or off for one channel and records the consent
     * when the effective choice changes.
     *
     * @param  array{category: string, channel: string, enabled: bool}  $args
     * @return array<string, mixed>
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $user */
        $user = Auth::user();
        $category = NotificationCategory::from($args['category']);
        $channel = $args['channel'];
        $enabled = $args['enabled'];

        if ($channel === 'in_app') {
            throw new Error("In-app notifications can't be turned off.");
        }
        if ($enabled && ! $this->matrix->isAvailable($user, $channel)) {
            throw new Error('Connect this app first.');
        }

        DB::transaction(function () use ($user, $category, $channel, $enabled): void {
            $before = $user->wantsChannel($category, $channel);

            $prefs = $user->notification_preferences ?? [];
            $prefs[$category->value][$channel] = $enabled;
            $user->update(['notification_preferences' => $prefs]);

            if ($before !== $enabled) {
                $this->consents->record($user, $category, $channel, $enabled, ConsentSource::Settings);
            }
        });

        return $this->matrix->row($user, $category);
    }
}
