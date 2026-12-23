<x-filament-panels::page>
    <form wire:submit.prevent="save" class="flex flex-col gap-6">
        {{ $this->form }}

        <div>
            <x-filament::button type="submit">
                Save gateways
            </x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
