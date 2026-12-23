<x-filament-panels::page>
    @php $status = $this->getStatus(); @endphp

    @if (! $status['reachable'])
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="danger">
            <x-slot name="heading">Fitscan unreachable</x-slot>
            <x-slot name="description">
                The Nidlo backend couldn't reach Fitscan's admin-status endpoint. Check FITSCAN_URL + FITSCAN_ADMIN_API_KEY in the backend env, then verify the service is up.
                @if (! empty($status['error']))
                    Last error: {{ $status['error'] }}
                @endif
            </x-slot>
        </x-filament::section>
    @else
        <div class="fi-wi-stats-overview-stats-ctn grid gap-6 md:grid-cols-2">
            @foreach ($this->getSummaryStats($status) as $stat)
                {{ $stat }}
            @endforeach
        </div>

        <x-filament::section icon="heroicon-o-cpu-chip">
            <x-slot name="heading">Workers</x-slot>
            <x-slot name="description">Live Celery workers responding to ping(). Zero usually means the worker process isn't running on the host.</x-slot>
            @if (count($status['workers_names']) > 0)
                <ul class="flex flex-col gap-y-2">
                    @foreach ($status['workers_names'] as $name)
                        <li class="flex items-center justify-between gap-x-3">
                            <span class="font-mono text-sm break-words">{{ $name }}</span>
                            <x-filament::badge color="success">Responding</x-filament::badge>
                        </li>
                    @endforeach
                </ul>
            @else
                <x-filament-tables::empty-state icon="heroicon-o-cpu-chip" heading="No workers responding" />
            @endif
        </x-filament::section>

        <x-filament::section icon="heroicon-o-queue-list">
            <x-slot name="heading">Broker queue</x-slot>
            <x-slot name="description">Pending tasks sitting in Redis waiting for a worker to pick them up. A growing queue means workers are saturated or down.</x-slot>
            <x-slot name="headerEnd">
                @if ($status['broker_reachable'])
                    <x-filament::badge color="success">Reachable</x-filament::badge>
                @else
                    <x-filament::badge color="danger">Unreachable</x-filament::badge>
                @endif
            </x-slot>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Probe metadata</x-slot>
            <div class="flex flex-col gap-y-1">
                <p class="text-sm font-mono">
                    Checked at: {{ $status['checked_at'] }}
                </p>
                <p class="text-xs">
                    Refresh this page to re-probe. There's no client-side polling - Fitscan's Celery health rarely changes within a single admin task and a 30-min idle session shouldn't be holding open keepalive HTTP to a Python service.
                </p>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
