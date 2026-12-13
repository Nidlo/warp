<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

use App\Enums\NotificationCategory;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

final class OrderWhatsappField
{
    /**
     * The client's number for a wa.me link, shown only to the order's
     * designer: a walk-in client's phone, or a linked client's verified
     * phone when they take order updates on WhatsApp. Digits only.
     */
    public function clientWhatsappNumber(Order $order): ?string
    {
        if (Auth::id() === null || Auth::id() !== $order->designer_id) {
            return null;
        }

        if ($order->client_id === null) {
            $phone = $order->client_phone;
        } else {
            /** @var User|null $client */
            $client = $order->client;
            $phone = $client !== null
                && $client->phone_verified_at !== null
                && $client->wantsChannel(NotificationCategory::Orders, 'whatsapp')
                ? $client->phone
                : null;
        }

        $digits = preg_replace('/\D/', '', (string) $phone);

        return $digits === '' ? null : $digits;
    }
}
