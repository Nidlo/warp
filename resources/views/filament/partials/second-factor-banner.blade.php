{{-- QA-AD-AUTH-004 (rev) — Soft banner. The AdminPanelProvider's
     renderHook gates rendering on `auth()->user()->hasAnyAdminSecondFactor()`,
     so this partial is reached only when the banner SHOULD show. No
     in-template auth check — keeps the render hook fast. --}}
<div
    role="status"
    aria-live="polite"
    data-testid="second-factor-suggestion-banner"
    class="w-full border-b border-amber-300 bg-amber-100 px-4 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"
>
    <div class="mx-auto flex max-w-screen-2xl flex-wrap items-center justify-between gap-x-6 gap-y-2">
        <span>
            <span class="font-semibold">Your admin account has no second factor.</span>
            Add one to harden access — it's optional, but recommended.
        </span>
        <a
            href="{{ \App\Filament\Pages\Auth\EnableTwoFactor::getUrl() }}"
            class="rounded-md bg-amber-900 px-3 py-1 font-medium text-amber-50 transition hover:bg-amber-800 dark:bg-amber-200 dark:text-amber-950 dark:hover:bg-amber-100"
        >
            Set up second factor
        </a>
    </div>
</div>
