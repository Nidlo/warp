<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

use App\Models\ContactChannel;

final class MessagingChannelField
{
    public function app(ContactChannel $channel): string
    {
        return $channel->channel->value;
    }
}
