<x-filament-panels::page>
    <x-filament::section icon="heroicon-o-banknotes">
        <x-slot name="heading">Service fees (defaults)</x-slot>
        <x-slot name="description">
            Global default Nidlo service fee applied when no country-specific row exists. Set country-level rates on the
            <x-filament::link :href="\App\Filament\Resources\PaymentSurchargeRateResource::getUrl('index')">Service fees (country)</x-filament::link>
            page; set per-designer overrides on the
            <x-filament::link :href="\App\Filament\Resources\DesignerPaymentSurchargeRateResource::getUrl('index')">Designer overrides</x-filament::link>
            page. Stored in system settings so you can change it without a redeploy.
        </x-slot>

        <form wire:submit.prevent="save" class="flex flex-col gap-6">
            {{ $this->form }}

            <div>
                <x-filament::button type="submit">
                    Save defaults
                </x-filament::button>
            </div>
        </form>
    </x-filament::section>
</x-filament-panels::page>
