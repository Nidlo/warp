<?php

declare(strict_types=1);

namespace App\Services\Messaging\Channels;

use App\Enums\ContactChannelType;
use App\Models\ContactChannel;
use App\Models\User;
use App\Services\Messaging\DeepLink;
use App\Services\Whatsapp\WhatsappClient;
use App\Services\Whatsapp\WhatsappException;

/**
 * Sends to the user's verified WhatsApp number. Within 24 hours of the
 * user's last message a free text goes out; after that only an approved
 * template may, billed at its category's rate.
 */
final class WhatsappChannel implements MessagingChannel
{
    private const SERVICE_WINDOW_HOURS = 24;

    public function __construct(private readonly WhatsappClient $whatsapp) {}

    public function key(): string
    {
        return 'whatsapp';
    }

    public function isAvailableFor(User $user): bool
    {
        return $this->whatsapp->isConfigured() && $this->numberOf($user) !== null;
    }

    public function send(User $user, OutboundMessage $message): DeliveryResult
    {
        $number = $this->numberOf($user);

        if ($number === null) {
            return DeliveryResult::failed('whatsapp_unavailable');
        }

        try {
            return $number->last_inbound_at?->gt(now()->subHours(self::SERVICE_WINDOW_HOURS))
                ? $this->sendText($number, $message)
                : $this->sendTemplate($number, $message);
        } catch (WhatsappException) {
            return DeliveryResult::failed('whatsapp_failed');
        }
    }

    private function sendText(ContactChannel $number, OutboundMessage $message): DeliveryResult
    {
        $link = $message->linkFor($this->key());
        $text = $message->title."\n".$message->body.($link === null ? '' : "\n".$link);

        return DeliveryResult::sent(
            $this->whatsapp->sendText($number->identifier, $text),
            $this->whatsapp->costOf('service'),
        );
    }

    /** The template's URL button is approved as `APP_URL/n/{{1}}`. */
    private function sendTemplate(ContactChannel $number, OutboundMessage $message): DeliveryResult
    {
        $template = $message->templateHint();
        $category = $template === null ? null : $this->whatsapp->templateCategory($template);

        if ($template === null || $category === null) {
            return DeliveryResult::failed('template_missing');
        }

        $buttonParam = $message->notificationId === null
            ? null
            : DeepLink::suffix($message->notificationId, $this->key());

        return DeliveryResult::sent(
            $this->whatsapp->sendTemplate($number->identifier, $template, [$message->body], $buttonParam),
            $this->whatsapp->costOf($category),
        );
    }

    private function numberOf(User $user): ?ContactChannel
    {
        return $user->contactChannels()
            ->active()
            ->where('channel', ContactChannelType::Whatsapp)
            ->first();
    }
}
