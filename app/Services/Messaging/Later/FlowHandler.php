<?php

declare(strict_types=1);

namespace App\Services\Messaging\Later;

/**
 * Answers WhatsApp Flows screens, such as the in-chat support agent's
 * actions. Off until `messaging.features.whatsapp_flows` is on.
 */
interface FlowHandler
{
    /**
     * Handle one screen submission and return the next screen's data.
     *
     * @param  array<string, mixed>  $submission
     * @return array<string, mixed>
     */
    public function handle(string $flowToken, array $submission): array;
}
