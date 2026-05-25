<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Fee settings</x-slot>
        <x-slot name="description">
            Everything that controls what the customer pays + what the designer receives. Use the sub-pages below (or click any item from the sidebar group).
        </x-slot>

        <div class="grid gap-3 sm:grid-cols-2">
            <a
                href="{{ \App\Filament\Pages\System\PaymentSurchargeDefaultsPage::getUrl() }}"
                class="block rounded-lg border border-gray-200 p-4 transition hover:border-primary-500 hover:bg-gray-50 dark:border-gray-700 dark:hover:border-primary-400 dark:hover:bg-gray-800"
            >
                <p class="font-semibold">Service fees (defaults)</p>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Global Nidlo margin added on top of the customer's payment when no country-specific row exists.</p>
            </a>

            <a
                href="{{ \App\Filament\Resources\PaymentSurchargeRateResource::getUrl('index') }}"
                class="block rounded-lg border border-gray-200 p-4 transition hover:border-primary-500 hover:bg-gray-50 dark:border-gray-700 dark:hover:border-primary-400 dark:hover:bg-gray-800"
            >
                <p class="font-semibold">Service fees (country)</p>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Per-country override on the customer service fee. One row per ISO-2 country.</p>
            </a>

            <a
                href="{{ \App\Filament\Resources\DesignerPaymentSurchargeRateResource::getUrl('index') }}"
                class="block rounded-lg border border-gray-200 p-4 transition hover:border-primary-500 hover:bg-gray-50 dark:border-gray-700 dark:hover:border-primary-400 dark:hover:bg-gray-800"
            >
                <p class="font-semibold">Service fees (designer overrides)</p>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Optional per-designer override on top of the country row. Used for partnership / promotional accounts.</p>
            </a>

            <a
                href="{{ \App\Filament\Pages\System\PlatformCommissionDefaultsPage::getUrl() }}"
                class="block rounded-lg border border-gray-200 p-4 transition hover:border-primary-500 hover:bg-gray-50 dark:border-gray-700 dark:hover:border-primary-400 dark:hover:bg-gray-800"
            >
                <p class="font-semibold">Platform commission (defaults)</p>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Global % deducted from designer payouts. Set to 0 to pay designers in full (the service-fee margin already covers our take).</p>
            </a>

            <a
                href="{{ \App\Filament\Resources\PlatformFeeOverrideResource::getUrl('index') }}"
                class="block rounded-lg border border-gray-200 p-4 transition hover:border-primary-500 hover:bg-gray-50 dark:border-gray-700 dark:hover:border-primary-400 dark:hover:bg-gray-800"
            >
                <p class="font-semibold">Commission overrides</p>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Per-designer override on the platform commission. For special deals / pilot partners.</p>
            </a>
        </div>
    </x-filament::section>
</x-filament-panels::page>
