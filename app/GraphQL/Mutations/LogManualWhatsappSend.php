<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\DeliveryStatus;
use App\Enums\NotificationCategory;
use App\Models\DeliveryLog;
use App\Models\Order;
use App\Models\User;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

final readonly class LogManualWhatsappSend
{
    private const PER_HOUR = 30;

    /**
     * Records that the order's designer opened WhatsApp to message the
     * client from their own phone.
     *
     * @param  array{orderId: string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();

        $order = Order::query()->whereKey($args['orderId'])->where('designer_id', $user->id)->first();
        if ($order === null) {
            throw new Error('Order not found.');
        }

        $key = 'whatsapp-manual:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            throw new Error('Too many attempts. Please try again later.');
        }
        RateLimiter::hit($key, 3600);

        DeliveryLog::create([
            'user_id' => $order->client_id,
            'channel' => 'whatsapp_manual',
            'category' => NotificationCategory::Orders->value,
            'status' => DeliveryStatus::Sent,
            'cost_estimate_minor' => 0,
        ]);

        return true;
    }
}
