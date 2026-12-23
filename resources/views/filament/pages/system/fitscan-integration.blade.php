<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Fitscan integration</x-slot>
        <x-slot name="description">
            URL and admin API key for talking to the Fitscan FastAPI service. Stored in <code>system_settings</code> so you can rotate without a redeploy. The corresponding <code>FITSCAN_URL</code> / <code>FITSCAN_ADMIN_API_KEY</code> env vars on the backend remain a fallback if no DB row is set.
        </x-slot>

        <form wire:submit.prevent="save">
            {{ $this->form }}

            <div class="mt-6">
                <x-filament::button type="submit" color="primary">
                    Save settings
                </x-filament::button>
            </div>
        </form>
    </x-filament::section>

    @if ($freshlyGeneratedKey)
        <x-filament::section icon="heroicon-o-key" icon-color="warning">
            <x-slot name="heading">New key - copy now</x-slot>
            <x-slot name="description">
                This is shown once. Future page loads will keep it in the password-style input above but won't surface a "copy" prompt.
            </x-slot>
            <x-filament::input.wrapper>
                <x-filament::input
                    type="text"
                    readonly
                    :value="$freshlyGeneratedKey"
                    class="font-mono"
                    aria-label="New Fitscan admin API key"
                />
            </x-filament::input.wrapper>
            <p class="mt-3 text-sm">
                Next step on the Fitscan host (whichever option suits your setup):
            </p>
            <ul class="mt-2 list-inside list-disc space-y-2 text-sm">
                <li>
                    Run <code>python -m fitscan.cli set-admin-key &lt;the-key&gt;</code> in the fitscan repo, then restart the Fitscan process.
                </li>
                <li>
                    OR paste it directly into <code>fitscan/.env</code> as <code>FITSCAN_ADMIN_API_KEY=&lt;the-key&gt;</code> and restart.
                </li>
                <li>
                    OR for local-only dev (loopback requests), set <code>FITSCAN_ALLOW_UNAUTHED_LOCALHOST=true</code> on the Fitscan side to skip the key check entirely.
                </li>
            </ul>
        </x-filament::section>
    @endif

    <x-filament::section>
        <x-slot name="heading">Procedure summary</x-slot>
        <ol class="flex flex-col gap-y-3 text-sm">
            <li class="flex items-start gap-x-3">
                <x-filament::badge color="gray">1</x-filament::badge>
                <span>Generate or paste a 64-hex key into the field above.</span>
            </li>
            <li class="flex items-start gap-x-3">
                <x-filament::badge color="gray">2</x-filament::badge>
                <span>Save settings - the key is now live on the backend.</span>
            </li>
            <li class="flex items-start gap-x-3">
                <x-filament::badge color="gray">3</x-filament::badge>
                <span>Propagate the same key to the Fitscan host (CLI or .env). Restart Fitscan.</span>
            </li>
            <li class="flex items-start gap-x-3">
                <x-filament::badge color="gray">4</x-filament::badge>
                <span>Click <strong>Test connection</strong> - green = round-trip works.</span>
            </li>
        </ol>
    </x-filament::section>
</x-filament-panels::page>
