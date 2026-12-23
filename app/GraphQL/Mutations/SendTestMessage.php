<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\DeliveryStatus;
use App\Enums\NotificationType;
use App\Models\DeliveryLog;
use App\Models\User;
use App\Services\Messaging\Channels\ChannelRegistry;
use App\Services\Messaging\Channels\OutboundMessage;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

final readonly class SendTestMessage
{
    private const PER_HOUR = 3;

    public function __construct(private ChannelRegistry $channels) {}

    /**
     * Sends the signed-in user a test message on one channel, so they can
     * see where their notifications will arrive.
     *
     * @param  array{channel: string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();
        $channel = $args['channel'] === 'in_app' ? null : $this->channels->get($args['channel']);

        if ($channel === null || ! $channel->isAvailableFor($user)) {
            throw new Error('Connect this app first.');
        }

        $key = 'notification-test:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            throw new Error("You've sent a few tests already. Try again later.");
        }
        RateLimiter::hit($key, 3600);

        $result = $channel->send($user, new OutboundMessage(
            type: NotificationType::OrderStatusChanged,
            title: 'Test message',
            body: 'This is a test from Nidlo. Updates you choose for this app will arrive like this.',
            actionUrl: '/notifications/preferences',
        ));

        DeliveryLog::create([
            'user_id' => $user->id,
            'channel' => $channel->key(),
            'category' => 'test',
            'status' => $result->ok ? DeliveryStatus::Sent : DeliveryStatus::Failed,
            'provider_message_id' => $result->providerMessageId,
            'cost_estimate_minor' => $result->costMinor,
            'error_code' => $result->errorCode,
        ]);

        return $result->ok;
    }
}
