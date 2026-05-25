<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Platform commission (defaults)</x-slot>
        <x-slot name="description">
            Default commission deducted from each designer payout. Set per-designer exceptions on the
            <a href="{{ \App\Filament\Resources\PlatformFeeOverrideResource::getUrl('index') }}" class="text-primary-600 underline">Fee overrides</a>
            page. Stored in <code>system_settings</code> so you can change it without a redeploy.
            With the Nidlo service-fee surcharge enabled, you can set this rate to <strong>0</strong>
            so designers receive the full payment.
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
