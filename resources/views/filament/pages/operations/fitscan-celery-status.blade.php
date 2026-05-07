<x-filament-panels::page>
    @php $status = $this->getStatus(); @endphp

    @if (! $status['reachable'])
        <x-filament::section>
            <x-slot name="heading">Fitscan unreachable</x-slot>
            <x-slot name="description">
                The Nidlo backend couldn't reach Fitscan's admin-status endpoint. Check FITSCAN_URL + FITSCAN_ADMIN_API_KEY in the backend env, then verify the service is up.
            </x-slot>
            @if (! empty($status['error']))
                <p class="text-sm font-mono text-red-600 dark:text-red-400">
                    Last error: {{ $status['error'] }}
                </p>
            @endif
        </x-filament::section>
    @else
        <x-filament::section>
            <x-slot name="heading">Workers</x-slot>
            <x-slot name="description">Live Celery workers responding to ping(). Zero usually means the worker process isn't running on the host.</x-slot>
            <div class="grid grid-cols-3 gap-4 text-sm">
                <div>
                    <div class="text-xs uppercase text-gray-500">Count</div>
                    <div class="text-2xl font-semibold">{{ $status['workers_count'] }}</div>
                </div>
                <div>
                    <div class="text-xs uppercase text-gray-500">Active tasks</div>
                    <div class="text-2xl font-semibold">{{ $status['active_tasks'] }}</div>
                </div>
                <div>
                    <div class="text-xs uppercase text-gray-500">Scheduled tasks</div>
                    <div class="text-2xl font-semibold">{{ $status['scheduled_tasks'] }}</div>
                </div>
            </div>
            @if (count($status['workers_names']) > 0)
                <div class="mt-4">
                    <div class="text-xs uppercase text-gray-500 mb-1">Worker names</div>
                    <ul class="font-mono text-xs space-y-1">
                        @foreach ($status['workers_names'] as $name)
                            <li class="rounded bg-gray-50 dark:bg-gray-800 px-2 py-1">{{ $name }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Broker queue</x-slot>
            <x-slot name="description">Pending tasks sitting in Redis waiting for a worker to pick them up. A growing queue means workers are saturated or down.</x-slot>
            <div class="grid grid-cols-2 gap-4 text-sm">
                <div>
                    <div class="text-xs uppercase text-gray-500">Reachable</div>
                    <div class="text-lg font-semibold {{ $status['broker_reachable'] ? 'text-emerald-600' : 'text-red-600' }}">
                        {{ $status['broker_reachable'] ? 'Yes' : 'No' }}
                    </div>
                </div>
                <div>
                    <div class="text-xs uppercase text-gray-500">Queue depth (`celery`)</div>
                    <div class="text-2xl font-semibold">
                        {{ $status['queue_depth'] === null ? '—' : $status['queue_depth'] }}
                    </div>
                </div>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Probe metadata</x-slot>
            <p class="text-sm text-gray-600 dark:text-gray-300 font-mono">
                Checked at: {{ $status['checked_at'] }}
            </p>
            <p class="text-xs text-gray-500 mt-2">
                Refresh this page to re-probe. There's no client-side polling — Fitscan's Celery health rarely changes within a single admin task and a 30-min idle session shouldn't be holding open keepalive HTTP to a Python service.
            </p>
        </x-filament::section>
    @endif
</x-filament-panels::page>
