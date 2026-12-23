<x-filament-widgets::widget>
    <x-filament::section icon="heroicon-o-clock">
        <x-slot name="heading">Scheduled tasks</x-slot>

        @if (empty($events))
            <x-filament-tables::empty-state
                icon="heroicon-o-clock"
                heading="No scheduled tasks found"
                description="Verify routes/console.php and that the scheduler is running on the server."
            />
        @else
            <ul class="flex flex-col gap-y-3">
                @foreach ($events as $event)
                    <li class="flex flex-col gap-y-1">
                        <p class="truncate text-sm font-medium">
                            {{ $event['command'] }}
                        </p>
                        <div class="flex items-center gap-x-3 text-xs">
                            <x-filament::badge color="gray" class="font-mono">{{ $event['expression'] }}</x-filament::badge>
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
