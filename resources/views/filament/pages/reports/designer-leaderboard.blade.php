<x-filament-panels::page>
    <x-filament::section>
        <form wire:submit.prevent>
            {{ $this->form }}
        </form>
    </x-filament::section>

    <x-filament::section>
        <x-filament-tables::container>
            <x-filament-tables::table>
                <x-slot name="header">
                    <x-filament-tables::header-cell name="rank">#</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="display_name">Designer</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="country">Country</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="orders" alignment="end">Orders</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="on_time" alignment="end">On-time</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="rating" alignment="end">Rating</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="gross" alignment="end">Gross</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="payout" alignment="end">Net payout</x-filament-tables::header-cell>
                </x-slot>

                @forelse ($this->getRows() as $i => $row)
                    <x-filament-tables::row>
                        <x-filament-tables::cell class="px-3 py-2 text-gray-500">{{ $i + 1 }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 font-medium">{{ $row['display_name'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2">{{ $row['country_code'] ?? '—' }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['orders_completed'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['on_time_pct'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['rating_avg'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['gross_ghs'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['payout_net_ghs'] }}</x-filament-tables::cell>
                    </x-filament-tables::row>
                @empty
                    <x-filament-tables::row>
                        <x-filament-tables::cell colspan="8" class="px-6 py-8 text-center text-gray-500">
                            No completed orders in the selected range.
                        </x-filament-tables::cell>
                    </x-filament-tables::row>
                @endforelse
            </x-filament-tables::table>
        </x-filament-tables::container>
    </x-filament::section>
</x-filament-panels::page>
