<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Fitscan integration</x-slot>
        <x-slot name="description">
            URL + admin API key for talking to the Fitscan FastAPI service. Stored in <code>system_settings</code> so you can rotate without a redeploy. The corresponding <code>FITSCAN_URL</code> / <code>FITSCAN_ADMIN_API_KEY</code> env vars on the backend remain a fallback if no DB row is set.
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

    @if ($freshlyGeneratedKey)
        <x-filament::section>
            <x-slot name="heading">New key - copy now</x-slot>
            <x-slot name="description">
                This is shown once. Future page loads will keep it in the password-style input above but won't surface a "copy" prompt.
            </x-slot>
            <div class="rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 font-mono text-sm text-emerald-900 dark:border-emerald-700 dark:bg-emerald-950 dark:text-emerald-100">
                {{ $freshlyGeneratedKey }}
            </div>
            <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">
                Next step on the Fitscan host (whichever option suits your setup):
            </p>
            <ul class="mt-2 list-disc pl-5 text-sm text-gray-600 dark:text-gray-300">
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
        <ol class="ml-5 list-decimal space-y-2 text-sm text-gray-700 dark:text-gray-200">
            <li>Generate or paste a 64-hex key into the field above.</li>
            <li>Save settings - the key is now live on the backend.</li>
            <li>Propagate the same key to the Fitscan host (CLI or .env). Restart Fitscan.</li>
            <li>Click <strong>Test connection</strong> - green = round-trip works.</li>
        </ol>
    </x-filament::section>
</x-filament-panels::page>
