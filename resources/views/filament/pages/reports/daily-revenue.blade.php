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
                    <x-filament-tables::header-cell name="date">Date</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="gross" alignment="end">Gross</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="orders" alignment="end">Orders</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="fees" alignment="end">Platform fees</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="net" alignment="end">Net payouts</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="refunds" alignment="end">Refunds</x-filament-tables::header-cell>
                </x-slot>

                @forelse ($this->getRows() as $row)
                    <x-filament-tables::row>
                        <x-filament-tables::cell class="px-3 py-2">{{ $row['date'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['gross_ghs'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['orders'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['fees_ghs'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['net_ghs'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['refunds_ghs'] }}</x-filament-tables::cell>
                    </x-filament-tables::row>
                @empty
                    <x-filament-tables::row>
                        <x-filament-tables::cell colspan="6" class="px-6 py-8 text-center text-gray-500">
                            No revenue in the selected range.
                        </x-filament-tables::cell>
                    </x-filament-tables::row>
                @endforelse
            </x-filament-tables::table>
        </x-filament-tables::container>
    </x-filament::section>
</x-filament-panels::page>
