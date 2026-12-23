<div class="flex flex-col gap-y-3 text-sm">
    <p>
        Webhook events applied to this payment (chronological - first applied id first):
    </p>
    <ol class="flex flex-col gap-y-2">
        @foreach ($events as $eventId)
            <li class="flex items-center gap-x-3">
                <x-filament::badge color="gray">{{ $loop->iteration }}</x-filament::badge>
                <span class="font-mono text-xs break-words">{{ $eventId }}</span>
            </li>
        @endforeach
    </ol>
    <p class="text-xs">
        Cross-reference these against the gateway dashboard to confirm whether duplicate events represent legitimate gateway retries (no action needed) or a webhook-replay attack (escalate to engineering).
    </p>
</div>
