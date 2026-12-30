<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Message;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessageSent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Message $message,
        /** @var list<string> */
        public readonly array $recipientIds,
        public readonly bool $teamOnly = false,
    ) {}

    /**
     * A team message goes only to the user channels of the people on the
     * team when it is sent, so someone removed from the team gets nothing.
     *
     * @return array<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $channels = array_map(fn (string $id) => new PrivateChannel('user.'.$id), $this->recipientIds);

        if ($this->teamOnly) {
            return $channels;
        }

        return [new PrivateChannel('conversation.'.$this->message->conversation_id), ...$channels];
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->message->id,
            'conversationId' => $this->message->conversation_id,
            'senderId' => $this->message->sender_id,
            'body' => $this->message->body,
            'mediaUrl' => $this->message->media_url,
            'mediaType' => $this->message->media_type,
            'createdAt' => $this->message->created_at?->toISOString(),
        ];
    }
}
