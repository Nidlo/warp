<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">SMS gateways</x-slot>
        <x-slot name="description">
            Pick which provider sends Nidlo's OTPs, order alerts and notifications. The primary is tried first; if it returns a failure the failover fires automatically. Stored in <code>system_settings</code> so a switch takes effect for the next outgoing SMS without a redeploy.
        </x-slot>

        <form wire:submit.prevent="save">
            {{ $this->form }}

            <div class="mt-4">
                <x-filament::button type="submit" color="primary">
                    Save gateways
                </x-filament::button>
            </div>
        </form>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Credentials</x-slot>
        <x-slot name="description">
            Each provider's keys still live in <code>.env</code>. Set the ones you intend to use:
        </x-slot>
        <ul class="list-disc space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
            <li><code>ARKESEL_API_KEY</code>, <code>ARKESEL_SENDER_ID</code></li>
            <li><code>HUBTEL_CLIENT_ID</code>, <code>HUBTEL_CLIENT_SECRET</code>, <code>HUBTEL_SENDER_ID</code></li>
            <li><code>MOOLRE_SMS_VASKEY</code>, <code>MOOLRE_SMS_SENDER_ID</code> (sender ID must be approved on app.moolre.com first)</li>
        </ul>
    </x-filament::section>
</x-filament-panels::page>
