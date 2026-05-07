<x-filament-panels::page>
    <x-filament::section>
        <form wire:submit.prevent>
            {{ $this->form }}
        </form>
    </x-filament::section>

    @php $usage = $this->getUsage(); @endphp

    @if (! $usage['reachable'])
        <x-filament::section>
            <x-slot name="heading">Fitscan unreachable</x-slot>
            <x-slot name="description">Couldn't pull usage stats. Check FITSCAN_URL + FITSCAN_ADMIN_API_KEY in the backend env, then verify the service is up.</x-slot>
            @if (! empty($usage['error']))
                <p class="text-sm font-mono text-red-600 dark:text-red-400">Last error: {{ $usage['error'] }}</p>
            @endif
        </x-filament::section>
    @else
        <x-filament::section>
            <x-slot name="heading">Summary</x-slot>
            <x-slot name="description">{{ $usage['from'] }} → {{ $usage['until'] }}</x-slot>
            <div class="grid grid-cols-2 md:grid-cols-5 gap-4 text-sm">
                <div>
                    <div class="text-xs uppercase text-gray-500">Total runs</div>
                    <div class="text-2xl font-semibold">{{ number_format($usage['total_measurements']) }}</div>
                </div>
                <div>
                    <div class="text-xs uppercase text-gray-500">Successful</div>
                    <div class="text-2xl font-semibold">{{ number_format($usage['successful_measurements']) }}</div>
                </div>
                <div>
                    <div class="text-xs uppercase text-gray-500">Error rate</div>
                    <div class="text-2xl font-semibold {{ $usage['error_rate'] >= 0.05 ? 'text-red-600' : '' }}">
                        {{ number_format($usage['error_rate'] * 100, 1) }}%
                    </div>
                </div>
                <div>
                    <div class="text-xs uppercase text-gray-500">Avg latency</div>
                    <div class="text-2xl font-semibold">
                        {{ $usage['avg_latency_ms'] === null ? '—' : number_format($usage['avg_latency_ms']).' ms' }}
                    </div>
                </div>
                <div>
                    <div class="text-xs uppercase text-gray-500">p95 latency</div>
                    <div class="text-2xl font-semibold">
                        {{ $usage['p95_latency_ms'] === null ? '—' : number_format($usage['p95_latency_ms']).' ms' }}
                    </div>
                </div>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Per-day breakdown</x-slot>
            <x-filament-tables::container>
                <x-filament-tables::table>
                    <x-slot name="header">
                        <x-filament-tables::header-cell name="day">Day</x-filament-tables::header-cell>
                        <x-filament-tables::header-cell name="total" alignment="end">Total runs</x-filament-tables::header-cell>
                        <x-filament-tables::header-cell name="succeeded" alignment="end">Succeeded</x-filament-tables::header-cell>
                        <x-filament-tables::header-cell name="failed" alignment="end">Failed</x-filament-tables::header-cell>
                    </x-slot>

                    @forelse ($usage['by_day'] as $row)
                        <x-filament-tables::row>
                            <x-filament-tables::cell class="px-3 py-2 font-mono text-xs">{{ $row['day'] }}</x-filament-tables::cell>
                            <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['total'] }}</x-filament-tables::cell>
                            <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['succeeded'] }}</x-filament-tables::cell>
                            <x-filament-tables::cell class="px-3 py-2 text-end {{ $row['failed'] > 0 ? 'text-red-600' : '' }}">{{ $row['failed'] }}</x-filament-tables::cell>
                        </x-filament-tables::row>
                    @empty
                        <x-filament-tables::row>
                            <x-filament-tables::cell colspan="4" class="px-6 py-8 text-center text-gray-500">
                                No measurement runs in the selected window.
                            </x-filament-tables::cell>
                        </x-filament-tables::row>
                    @endforelse
                </x-filament-tables::table>
            </x-filament-tables::container>
        </x-filament::section>

        @if (count($usage['by_error_kind']) > 0)
            <x-filament::section>
                <x-slot name="heading">Failures by kind</x-slot>
                <x-slot name="description">Bucketed by the failure mode reported at the route boundary.</x-slot>
                <x-filament-tables::container>
                    <x-filament-tables::table>
                        <x-slot name="header">
                            <x-filament-tables::header-cell name="kind">Kind</x-filament-tables::header-cell>
                            <x-filament-tables::header-cell name="count" alignment="end">Count</x-filament-tables::header-cell>
                        </x-slot>

                        @foreach ($usage['by_error_kind'] as $row)
                            <x-filament-tables::row>
                                <x-filament-tables::cell class="px-3 py-2 font-mono text-xs">{{ $row['error_kind'] }}</x-filament-tables::cell>
                                <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['count'] }}</x-filament-tables::cell>
                            </x-filament-tables::row>
                        @endforeach
                    </x-filament-tables::table>
                </x-filament-tables::container>
            </x-filament::section>
        @endif

        <x-filament::section>
            <x-slot name="heading">Anthropic spend</x-slot>
            <p class="text-sm text-gray-600 dark:text-gray-300">
                Spend on the Claude validator model lives in Anthropic's own billing console — we deliberately don't mirror it here so there's a single source of truth.
            </p>
            <a href="https://console.anthropic.com/settings/billing" target="_blank" rel="noopener noreferrer" class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">
                Open Anthropic console →
            </a>
        </x-filament::section>
    @endif
</x-filament-panels::page>
