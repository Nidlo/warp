<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Service fees (defaults)</x-slot>
        <x-slot name="description">
            Global default Nidlo service fee applied when no country-specific row exists. Set country-level rates on the
            <a href="{{ \App\Filament\Resources\PaymentSurchargeRateResource::getUrl('index') }}" class="text-primary-600 underline">Service fees (country)</a>
            page; set per-designer overrides on the
            <a href="{{ \App\Filament\Resources\DesignerPaymentSurchargeRateResource::getUrl('index') }}" class="text-primary-600 underline">Designer overrides</a>
            page. Stored in <code>system_settings</code> so you can change it without a redeploy.
        </x-slot>

        <form wire:submit.prevent="save">
            {{ $this->form }}

            <div class="mt-4">
                <x-filament::button type="submit" color="primary">
                    Save defaults
                </x-filament::button>
            </div>
        </form>
    </x-filament::section>
</x-filament-panels::page>
