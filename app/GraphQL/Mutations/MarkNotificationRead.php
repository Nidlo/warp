<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class MarkNotificationRead
{
    /**
     * @param  array{id: string}  $args
     */
    public function __invoke(mixed $root, array $args): Notification
    {
        /** @var User $user */
        $user = Auth::user();

        $notification = Notification::find($args['id']);

        if ($notification === null || $notification->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'id' => ['Notification not found.'],
            ]);
        }

        $notification->markAsRead();

        return $notification;
    }
}
