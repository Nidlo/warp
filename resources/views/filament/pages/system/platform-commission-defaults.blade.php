<x-filament-panels::page>
    <x-filament::section icon="heroicon-o-receipt-percent">
        <x-slot name="heading">Platform commission (defaults)</x-slot>
        <x-slot name="description">
            Default commission deducted from each designer payout. Set per-designer exceptions on the
            <x-filament::link :href="\App\Filament\Resources\PlatformFeeOverrideResource::getUrl('index')">Fee overrides</x-filament::link>
            page. Stored in system settings so you can change it without a redeploy.
            With the Nidlo service-fee surcharge enabled, you can set this rate to 0
            so designers receive the full payment.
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
