<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">Fraud signals (last 7d)</x-slot>

        @if (count($rows) === 0)
            <p class="text-sm text-gray-500 dark:text-gray-400">
                No risk signals tripped in the last 7 days.
            </p>
        @else
            <x-filament-tables::container>
                <x-filament-tables::table>
                    <x-slot name="header">
                        <x-filament-tables::header-cell name="user">User</x-filament-tables::header-cell>
                        <x-filament-tables::header-cell name="score" alignment="end">Score</x-filament-tables::header-cell>
                        <x-filament-tables::header-cell name="failed" alignment="end">Failed pmts</x-filament-tables::header-cell>
                        <x-filament-tables::header-cell name="refunds" alignment="end">Refund rate</x-filament-tables::header-cell>
                        <x-filament-tables::header-cell name="wallets" alignment="end">Wallets 7d</x-filament-tables::header-cell>
                        <x-filament-tables::header-cell name="unsuspends" alignment="end">Unsuspends 30d</x-filament-tables::header-cell>
                    </x-slot>

                    @foreach ($rows as $r)
                        <x-filament-tables::row>
                            <x-filament-tables::cell class="px-3 py-2 font-medium">
                                <a href="/admin/users/{{ $r['user_id'] }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ $r['name'] }}</a>
                            </x-filament-tables::cell>
                            <x-filament-tables::cell class="px-3 py-2 text-end">
                                <x-filament::badge :color="\App\Filament\Widgets\FraudSignalsWidget::scoreColor($r['score'])">{{ $r['score'] }}</x-filament::badge>
                            </x-filament-tables::cell>
                            <x-filament-tables::cell class="px-3 py-2 text-end">{{ $r['failed_payments'] }}</x-filament-tables::cell>
                            <x-filament-tables::cell class="px-3 py-2 text-end">{{ $r['refund_rate'] === null ? '-' : (int) round($r['refund_rate'] * 100).'%' }}</x-filament-tables::cell>
                            <x-filament-tables::cell class="px-3 py-2 text-end">{{ $r['wallets_added_7d'] }}</x-filament-tables::cell>
                            <x-filament-tables::cell class="px-3 py-2 text-end">{{ $r['unsuspends_30d'] }}</x-filament-tables::cell>
                        </x-filament-tables::row>
                    @endforeach
                </x-filament-tables::table>
            </x-filament-tables::container>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
