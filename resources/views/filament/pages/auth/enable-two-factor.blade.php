<x-filament-panels::page>
    @php
        /** @var \App\Models\User $admin */
        $admin = auth()->user();
        $enabled = $admin?->hasTwoFactorEnabled();
    @endphp

    @if ($enabled)
        <x-filament::section>
            <x-slot name="heading">Two-factor authentication is enabled</x-slot>
            <x-slot name="description">
                You'll be prompted for a 6-digit code on every admin login. Use your authenticator app, or one of the recovery codes you saved at enrollment.
            </x-slot>
            <p class="text-sm text-gray-600 dark:text-gray-300">
                Lost your device? Disable 2FA to wipe the current secret + recovery codes, then re-enroll with a fresh QR code.
            </p>
        </x-filament::section>
    @endif

    @if ($freshRecoveryCodes !== null)
        <x-filament::section>
            <x-slot name="heading">Recovery codes - save these now</x-slot>
            <x-slot name="description">
                These 8 codes are shown ONCE. Each one logs you in if you lose your authenticator. Treat them like passwords.
            </x-slot>
            <div class="grid grid-cols-2 gap-2 font-mono text-sm md:grid-cols-4">
                @foreach ($freshRecoveryCodes as $code)
                    <div class="rounded border border-gray-200 bg-gray-50 px-3 py-2 dark:border-gray-700 dark:bg-gray-800">
                        {{ $code }}
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    @if (! $enabled)
        <x-filament::section>
            <x-slot name="heading">Set up two-factor authentication</x-slot>
            <x-slot name="description">
                Scan the QR code with Google Authenticator, 1Password, or any TOTP app. Then enter the 6-digit code below to confirm.
            </x-slot>

            @if ($pendingQrCode)
                <div class="flex flex-col items-start gap-4 md:flex-row md:items-center">
                    <div class="rounded border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-100">
                        {!! $pendingQrCode !!}
                    </div>
                    <div class="space-y-2 text-sm">
                        <p class="text-gray-700 dark:text-gray-200">
                            Or enter this secret manually:
                        </p>
                        <code class="block rounded bg-gray-100 px-3 py-2 font-mono text-xs dark:bg-gray-800">{{ $pendingSecret }}</code>
                    </div>
                </div>
            @endif

            <form wire:submit.prevent="verifyAndEnable" class="mt-6 space-y-4">
                {{ $this->form }}
                <x-filament::button type="submit" color="success">
                    Verify and enable 2FA
                </x-filament::button>
            </form>
        </x-filament::section>
    @endif
</x-filament-panels::page>
