<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">Scheduled tasks</x-slot>

        @if (empty($events))
            <p class="text-sm text-gray-500 dark:text-gray-400">
                No scheduled tasks found. Verify <code>routes/console.php</code> and that the scheduler is running on the server.
            </p>
        @else
            <ul class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($events as $event)
                    <li class="py-2">
                        <p class="truncate text-sm font-medium text-gray-900 dark:text-gray-100">
                            {{ $event['command'] }}
                        </p>
                        <div class="mt-0.5 flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                            <code class="rounded bg-gray-100 px-1.5 py-0.5 font-mono dark:bg-gray-800">{{ $event['expression'] }}</code>
                            @if ($event['description'])
                                <span class="truncate">{{ $event['description'] }}</span>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
