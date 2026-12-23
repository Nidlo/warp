<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Date range</x-slot>
        <x-slot name="description">Cohorts group users by the week they signed up.</x-slot>
        <form wire:submit.prevent>
            {{ $this->form }}
        </form>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Signup cohorts</x-slot>
        <x-slot name="description">Each stage counts users from the cohort who have reached it so far. Percentages are of signups.</x-slot>
        <x-filament-tables::container>
            <x-filament-tables::table>
                <x-slot name="header">
                    <x-filament-tables::header-cell name="cohort_week">Cohort week</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="signups" alignment="end">Signups</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="onboarded" alignment="end">Onboarded</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="first_commission" alignment="end">First commission</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="first_payment" alignment="end">First payment</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="pct_onboarded" alignment="end">% onboarded</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="pct_first_commission" alignment="end">% commissioned</x-filament-tables::header-cell>
                    <x-filament-tables::header-cell name="pct_first_payment" alignment="end">% paid</x-filament-tables::header-cell>
                </x-slot>

                @forelse ($this->getRows() as $row)
                    <x-filament-tables::row>
                        <x-filament-tables::cell class="px-3 py-2">{{ $row['cohort_week'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['signups'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['onboarded'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['first_commission'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['first_payment_success'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['pct_onboarded'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['pct_first_commission'] }}</x-filament-tables::cell>
                        <x-filament-tables::cell class="px-3 py-2 text-end">{{ $row['pct_first_payment'] }}</x-filament-tables::cell>
                    </x-filament-tables::row>
                @empty
                    <x-filament-tables::row>
                        <x-filament-tables::cell colspan="8">
                            <x-filament-tables::empty-state
                                icon="heroicon-o-user-group"
                                heading="No signup cohorts in the selected range"
                            />
                        </x-filament-tables::cell>
                    </x-filament-tables::row>
                @endforelse
            </x-filament-tables::table>
        </x-filament-tables::container>
    </x-filament::section>
</x-filament-panels::page>
