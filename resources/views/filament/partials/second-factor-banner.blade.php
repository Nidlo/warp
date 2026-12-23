{{-- Soft banner. The AdminPanelProvider's
     renderHook gates rendering on `auth()->user()->hasAnyAdminSecondFactor()`,
     so this partial is reached only when the banner SHOULD show. No
     in-template auth check - keeps the render hook fast. --}}
<div
    role="status"
    aria-live="polite"
    data-testid="second-factor-suggestion-banner"
    style="{{ \Filament\Support\get_color_css_variables('warning', shades: [50, 400, 600]) }}"
    class="fi-color-custom w-full bg-custom-50 px-4 py-2 text-sm text-custom-600 dark:bg-custom-400/10 dark:text-custom-400"
>
    <div class="mx-auto flex max-w-screen-2xl flex-wrap items-center justify-between gap-x-6 gap-y-2">
        <span>
            <span class="font-semibold">Your admin account has no second factor.</span>
            Add one to harden access - it's optional, but recommended.
        </span>
        <x-filament::button
            tag="a"
            size="sm"
            color="warning"
            icon="heroicon-o-shield-check"
            :href="\App\Filament\Pages\Auth\EnableTwoFactor::getUrl()"
        >
            Set up second factor
        </x-filament::button>
    </div>
</div>
