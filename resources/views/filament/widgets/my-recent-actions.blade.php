<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">My recent actions</x-slot>

        @if ($actions->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">
                You haven't taken any audited actions yet. Once you approve a verification, issue a refund, or change a user's status, the entry will appear here.
            </p>
        @else
            <ul class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($actions as $log)
                    <li class="flex items-start justify-between gap-3 py-2">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-gray-900 dark:text-gray-100">
                                {{ $log->action }}
                            </p>
                            @if ($log->subject_type)
                                <p class="truncate text-xs text-gray-500 dark:text-gray-400">
                                    {{ class_basename($log->subject_type) }}
                                    @if ($log->subject_id)
                                        - {{ \Illuminate\Support\Str::limit($log->subject_id, 8, '') }}
                                    @endif
                                </p>
                            @endif
                        </div>
                        <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400" title="{{ $log->created_at?->toDateTimeString() }}">
                            {{ $log->created_at?->diffForHumans() ?? '-' }}
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
