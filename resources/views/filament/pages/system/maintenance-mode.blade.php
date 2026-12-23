<x-filament-panels::page>
    @php $status = $this->getStatus(); @endphp

    @if ($status['active'])
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="warning">
            <x-slot name="heading">Maintenance mode is active</x-slot>
            <x-slot name="description">
                The PWA is showing the banner to all clients. Admin panel is unaffected. Disable from the action button above.
            </x-slot>
            <x-slot name="headerEnd">
                <x-filament::badge color="warning">Active</x-filament::badge>
            </x-slot>
            <dl class="grid gap-3 text-sm md:grid-cols-2">
                <div class="flex flex-col gap-y-1">
                    <dt class="font-medium">Banner message</dt>
                    <dd class="break-words">{{ $status['message'] }}</dd>
                </div>
                <div class="flex flex-col gap-y-1">
                    <dt class="font-medium">Active since</dt>
                    <dd class="font-mono">{{ $status['since'] }}</dd>
                </div>
            </dl>
        </x-filament::section>
    @else
        <x-filament::section icon="heroicon-o-check-circle" icon-color="success">
            <x-slot name="heading">Maintenance mode is off</x-slot>
            <x-slot name="description">
                Clients see Nidlo normally. Use "Enable maintenance mode" before a coordinated deploy so the PWA shows the banner across all tabs.
            </x-slot>
            <x-slot name="headerEnd">
                <x-filament::badge color="gray">Off</x-filament::badge>
            </x-slot>
            <p class="text-sm">
                The flag lives in Redis and is read by the PWA via <code>GET /api/system/maintenance</code> (unauthenticated, throttled 120/min/IP). Toggling does NOT 503 the admin panel - operator access is preserved during the outage so you can flip it back off.
            </p>
        </x-filament::section>
    @endif
</x-filament-panels::page>
