<x-filament-widgets::widget>
    <x-filament::section icon="heroicon-o-clipboard-document-list">
        <x-slot name="heading">My recent actions</x-slot>

        @if ($actions->isEmpty())
            <x-filament-tables::empty-state
                icon="heroicon-o-clipboard-document-list"
                heading="No recent actions"
                description="You haven't taken any audited actions yet. Once you approve a verification, issue a refund, or change a user's status, the entry will appear here."
            />
        @else
            <ul class="flex flex-col gap-y-3">
                @foreach ($actions as $log)
                    <li class="flex items-start justify-between gap-x-3">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium">
                                {{ $log->action }}
                            </p>
                            @if ($log->subject_type)
                                <p class="truncate font-mono text-xs">
                                    {{ class_basename($log->subject_type) }}
                                    @if ($log->subject_id)
                                        - {{ \Illuminate\Support\Str::limit($log->subject_id, 8, '') }}
                                    @endif
                                </p>
                            @endif
                        </div>
                        <span class="shrink-0 text-xs" title="{{ $log->created_at?->toDateTimeString() }}">
                            {{ $log->created_at?->diffForHumans() ?? '-' }}
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
