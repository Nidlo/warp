<div class="space-y-2">
    <p class="text-sm text-gray-700 dark:text-gray-300">
        Webhook events applied to this payment (chronological - first applied id first):
    </p>
    <ol class="list-decimal space-y-1 pl-5 text-sm text-gray-900 dark:text-gray-100">
        @foreach ($events as $eventId)
            <li>
                <code class="rounded bg-gray-100 px-1.5 py-0.5 font-mono text-xs dark:bg-gray-800">{{ $eventId }}</code>
            </li>
        @endforeach
    </ol>
    <p class="text-xs text-gray-500 dark:text-gray-400">
        Cross-reference these against the gateway dashboard to confirm whether duplicate events represent legitimate gateway retries (no action needed) or a webhook-replay attack (escalate to engineering).
    </p>
</div>
