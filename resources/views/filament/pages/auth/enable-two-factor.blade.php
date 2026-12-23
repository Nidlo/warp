<x-filament-panels::page>
    @php
        /** @var \App\Models\User $admin */
        $admin = auth()->user();
        $enabled = $admin?->hasTwoFactorEnabled();
    @endphp

    @if ($enabled)
        <x-filament::section icon="heroicon-o-shield-check" icon-color="success">
            <x-slot name="heading">Two-factor authentication is enabled</x-slot>
            <x-slot name="description">
                You'll be prompted for a 6-digit code on every admin login. Use your authenticator app, or one of the recovery codes you saved at enrollment.
                Lost your device? Disable 2FA to wipe the current secret + recovery codes, then re-enroll with a fresh QR code.
            </x-slot>
        </x-filament::section>
    @endif

    @if ($freshRecoveryCodes !== null)
        <x-filament::section icon="heroicon-o-key" icon-color="warning">
            <x-slot name="heading">Recovery codes - save these now</x-slot>
            <x-slot name="description">
                These 8 codes are shown ONCE. Each one logs you in if you lose your authenticator. Treat them like passwords.
            </x-slot>
            <div class="flex flex-wrap gap-2">
                @foreach ($freshRecoveryCodes as $code)
                    <x-filament::badge color="gray" size="lg" class="font-mono">{{ $code }}</x-filament::badge>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    @if (! $enabled)
        <x-filament::section icon="heroicon-o-qr-code">
            <x-slot name="heading">Set up two-factor authentication</x-slot>
            <x-slot name="description">
                Scan the QR code with Google Authenticator, 1Password, or any TOTP app. Then enter the 6-digit code below to confirm.
            </x-slot>

            <div class="flex flex-col gap-6">
                @if ($pendingQrCode)
                    <div class="flex flex-col items-start gap-4 md:flex-row md:items-center">
                        <div class="rounded-lg bg-white p-4 ring-1 ring-gray-950/5">
                            {!! $pendingQrCode !!}
                        </div>
                        <div class="flex flex-col gap-y-2 text-sm">
                            <p>Or enter this secret manually:</p>
                            <x-filament::input.wrapper>
                                <x-filament::input type="text" readonly :value="$pendingSecret" class="font-mono" />
                            </x-filament::input.wrapper>
                        </div>
                    </div>
                @endif

                <form wire:submit.prevent="verifyAndEnable" class="flex flex-col gap-6">
                    {{ $this->form }}
                    <div>
                        <x-filament::button type="submit">
                            Verify and enable 2FA
                        </x-filament::button>
                    </div>
                </form>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
