<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Date range</x-slot>
        <x-slot name="description">Counts orders by the client's country and city. Order date is when the order was created.</x-slot>
        <form wire:submit.prevent>
            {{ $this->form }}
        </form>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Orders by country</x-slot>
        <x-slot name="description">All countries with at least one order in the selected range, ranked by order count.</x-slot>

        <x-filament-tables::container>
            <x-filament-tables::table>
                <x-slot name="header">
                    <x-filament-tables::header-cell name="country">Country</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="orders" alignment="end">Orders</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="designers" alignment="end">Distinct designers</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="clients" alignment="end">Distinct clients</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="pct" alignment="end">% of total</x-filament-tables::header-cell>
                </x-slot>

                @forelse ($this->getCountryRows() as $row)
                    <x-filament-tables::row>
                        <x-filament-tables::cell class="px-3 py-2">
                            <div class="flex items-center gap-x-2">
                                <x-filament::badge color="gray">{{ $row['country_code'] }}</x-filament::badge>
                                <span class="font-medium">{{ $row['country_name'] }}</span>
                            </div>
                        </x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['order_count'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['distinct_designers'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['distinct_clients'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end font-medium">{{ $row['pct_of_total'] }}</x-filament-tables::cell>
                    </x-filament-tables::row>
                @empty
                    <x-filament-tables::row>
                        <x-filament-tables::cell colspan="5">
                            <x-filament-tables::empty-state
                                icon="heroicon-o-globe-europe-africa"
                                heading="No orders in the selected range"
                            />
                        </x-filament-tables::cell>
                    </x-filament-tables::row>
                @endforelse
            </x-filament-tables::table>
        </x-filament-tables::container>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Orders by city (top 20)</x-slot>
        <x-slot name="description">Top 20 cities by order count. Use the CSV export above for a deeper view (top 50).</x-slot>

        <x-filament-tables::container>
            <x-filament-tables::table>
                <x-slot name="header">
                    <x-filament-tables::header-cell name="city">City</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="country" alignment="end">Country</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="orders" alignment="end">Orders</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="designers" alignment="end">Distinct designers</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="pct" alignment="end">% of total</x-filament-tables::header-cell>
                </x-slot>

                @forelse ($this->getCityRows() as $row)
                    <x-filament-tables::row>
                        <x-filament-tables::cell class="px-3 py-2 font-medium">{{ $row['city'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2">
                            <div class="flex justify-end">
                                <x-filament::badge color="gray">{{ $row['country_code'] }}</x-filament::badge>
                            </div>
                        </x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['order_count'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['distinct_designers'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end font-medium">{{ $row['pct_of_total'] }}</x-filament-tables::cell>
                    </x-filament-tables::row>
                @empty
                    <x-filament-tables::row>
                        <x-filament-tables::cell colspan="5">
                            <x-filament-tables::empty-state
                                icon="heroicon-o-map-pin"
                                heading="No cities with orders in the selected range"
                            />
                        </x-filament-tables::cell>
                    </x-filament-tables::row>
                @endforelse
            </x-filament-tables::table>
        </x-filament-tables::container>
    </x-filament::section>
</x-filament-panels::page>
