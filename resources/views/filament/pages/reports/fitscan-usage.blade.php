<x-filament-panels::page>
    <x-filament::section>
        <form wire:submit.prevent>
            {{ $this->form }}
        </form>
    </x-filament::section>

    @php $usage = $this->getUsage(); @endphp

    @if (! $usage['reachable'])
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="danger">
            <x-slot name="heading">Fitscan unreachable</x-slot>
            <x-slot name="description">
                Couldn't pull usage stats. Check FITSCAN_URL + FITSCAN_ADMIN_API_KEY in the backend env, then verify the service is up.
                @if (! empty($usage['error']))
                    Last error: {{ $usage['error'] }}
                @endif
            </x-slot>
        </x-filament::section>
    @else
        <x-filament::section>
            <x-slot name="heading">Summary</x-slot>
            <x-slot name="description">{{ $usage['from'] }} → {{ $usage['until'] }}</x-slot>
            <div class="fi-wi-stats-overview-stats-ctn grid gap-6 md:grid-cols-3">
                @foreach ($this->getSummaryStats($usage) as $stat)
                    {{ $stat }}
                @endforeach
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
                            <x-filament-tables::cell class="px-3 py-2 text-end">
                                @if ($row['failed'] > 0)
                                    <x-filament::badge color="danger" class="inline-flex">{{ $row['failed'] }}</x-filament::badge>
                                @else
                                    {{ $row['failed'] }}
                                @endif
                            </x-filament-tables::cell>
                        </x-filament-tables::row>
                    @empty
                        <x-filament-tables::row>
                            <x-filament-tables::cell colspan="4">
                                <x-filament-tables::empty-state
                                    icon="heroicon-o-camera"
                                    heading="No measurement runs in the selected window"
                                />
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
            <x-slot name="description">
                Spend on the Claude validator model lives in Anthropic's own billing console - we deliberately don't mirror it here so there's a single source of truth.
            </x-slot>
            <x-filament::link
                href="https://console.anthropic.com/settings/billing"
                target="_blank"
                rel="noopener noreferrer"
                icon="heroicon-m-arrow-top-right-on-square"
                icon-position="after"
            >
                Open Anthropic console
            </x-filament::link>
        </x-filament::section>
    @endif
</x-filament-panels::page>
