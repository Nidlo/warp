<x-filament-panels::page>
    @php $status = $this->getStatus(); @endphp

    @if ($status['active'])
        <x-filament::section>
            <x-slot name="heading">Maintenance mode is ACTIVE</x-slot>
            <x-slot name="description">
                The PWA is showing the banner to all clients. Admin panel is unaffected. Disable from the action button above.
            </x-slot>
            <div class="space-y-2 text-sm">
                <div>
                    <span class="font-semibold text-gray-700 dark:text-gray-200">Banner message:</span>
                    <span class="text-gray-900 dark:text-gray-100">{{ $status['message'] }}</span>
                </div>
                <div>
                    <span class="font-semibold text-gray-700 dark:text-gray-200">Active since:</span>
                    <span class="font-mono text-gray-900 dark:text-gray-100">{{ $status['since'] }}</span>
                </div>
            </div>
        </x-filament::section>
    @else
        <x-filament::section>
            <x-slot name="heading">Maintenance mode is OFF</x-slot>
            <x-slot name="description">
                Clients see Nidlo normally. Use "Enable maintenance mode" before a coordinated deploy so the PWA shows the banner across all tabs.
            </x-slot>
            <p class="text-sm text-gray-600 dark:text-gray-300">
                The flag lives in Redis and is read by the PWA via <code>GET /api/system/maintenance</code> (unauthenticated, throttled 120/min/IP). Toggling does NOT 503 the admin panel — operator access is preserved during the outage so you can flip it back off.
            </p>
        </x-filament::section>
    @endif
</x-filament-panels::page>
