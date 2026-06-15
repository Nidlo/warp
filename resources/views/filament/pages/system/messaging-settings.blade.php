<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Messaging settings</x-slot>
        <x-slot name="description">
            Email (Resend) credentials and the outbound-message log retention window. Values are stored in <code>system_settings</code> so you can rotate the Resend key or change the from-identity without a redeploy; the <code>RESEND_API_KEY</code> / <code>MAIL_FROM_*</code> env vars remain a fallback if no DB row is set.
        </x-slot>

        <form wire:submit.prevent="save">
            {{ $this->form }}

            <div class="mt-4">
                <x-filament::button type="submit" color="primary">
                    Save settings
                </x-filament::button>
            </div>
        </form>
    </x-filament::section>
</x-filament-panels::page>
