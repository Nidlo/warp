<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Fee settings</x-slot>
        <x-slot name="description">
            Everything that controls what the customer pays and what the designer receives. Open a card below, or use the sidebar group.
        </x-slot>

        <div class="grid gap-3 md:grid-cols-2">
            <a
                href="{{ \App\Filament\Pages\System\PaymentSurchargeDefaultsPage::getUrl() }}"
                class="block h-full rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-primary-600"
            >
                <x-filament::section compact icon="heroicon-o-adjustments-horizontal" icon-color="primary" class="h-full">
                    <x-slot name="heading">Service fees (defaults)</x-slot>
                    <x-slot name="description">Global Nidlo margin added on top of the customer's payment when no country-specific row exists.</x-slot>
                </x-filament::section>
            </a>

            <a
                href="{{ \App\Filament\Resources\PaymentSurchargeRateResource::getUrl('index') }}"
                class="block h-full rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-primary-600"
            >
                <x-filament::section compact icon="heroicon-o-globe-europe-africa" icon-color="primary" class="h-full">
                    <x-slot name="heading">Service fees (country)</x-slot>
                    <x-slot name="description">Per-country override on the customer service fee. One row per ISO-2 country.</x-slot>
                </x-filament::section>
            </a>

            <a
                href="{{ \App\Filament\Resources\DesignerPaymentSurchargeRateResource::getUrl('index') }}"
                class="block h-full rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-primary-600"
            >
                <x-filament::section compact icon="heroicon-o-identification" icon-color="primary" class="h-full">
                    <x-slot name="heading">Service fees (designer overrides)</x-slot>
                    <x-slot name="description">Optional per-designer override on top of the country row. Used for partnership / promotional accounts.</x-slot>
                </x-filament::section>
            </a>

            <a
                href="{{ \App\Filament\Pages\System\PlatformCommissionDefaultsPage::getUrl() }}"
                class="block h-full rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-primary-600"
            >
                <x-filament::section compact icon="heroicon-o-receipt-percent" icon-color="primary" class="h-full">
                    <x-slot name="heading">Platform commission (defaults)</x-slot>
                    <x-slot name="description">Global % deducted from designer payouts. Set to 0 to pay designers in full (the service-fee margin already covers our take).</x-slot>
                </x-filament::section>
            </a>

            <a
                href="{{ \App\Filament\Resources\PlatformFeeOverrideResource::getUrl('index') }}"
                class="block h-full rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-primary-600"
            >
                <x-filament::section compact icon="heroicon-o-user-group" icon-color="primary" class="h-full">
                    <x-slot name="heading">Commission overrides</x-slot>
                    <x-slot name="description">Per-designer override on the platform commission. For special deals / pilot partners.</x-slot>
                </x-filament::section>
            </a>
        </div>
    </x-filament::section>
</x-filament-panels::page>
