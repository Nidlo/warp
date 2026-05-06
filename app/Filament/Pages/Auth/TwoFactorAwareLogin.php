<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Services\Auth\TwoFactorService;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Facades\Filament;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Filament\Models\Contracts\FilamentUser;
use Filament\Pages\Auth\Login;
use Illuminate\Validation\ValidationException;

/**
 * QA-AD-AUTH-004 / QA-AD-AUTH-010 — Adds a TOTP / recovery-code challenge
 * step after a successful password verification when the admin has 2FA
 * enabled. Falls through to standard Filament login for admins without 2FA.
 *
 * Flow:
 *   1. Admin submits email + password → credentials validated WITHOUT
 *      committing to session (via guard->once()).
 *   2. If hasTwoFactorEnabled() → store challenged_user_id + remember flag,
 *      switch the form schema to a 2FA input. No session commit yet.
 *   3. Admin submits 6-digit code (or recovery code w/ toggle) → verify;
 *      on success commit login + regenerate session.
 */
class TwoFactorAwareLogin extends Login
{
    public ?string $challengedUserId = null;

    public bool $challengedRemember = false;

    public bool $useRecoveryCode = false;

    public function authenticate(): ?LoginResponse
    {
        if ($this->challengedUserId !== null) {
            return $this->completeTwoFactorChallenge();
        }

        return $this->beginAuthentication();
    }

    private function beginAuthentication(): ?LoginResponse
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        $data = $this->form->getState();
        $credentials = $this->getCredentialsFromFormData($data);
        $remember = (bool) ($data['remember'] ?? false);

        // once() validates without committing to the session, so we can branch
        // on 2FA before deciding whether to log the user in for real.
        if (! Filament::auth()->once($credentials)) {
            $this->throwFailureValidationException();
        }

        /** @var User $user */
        $user = Filament::auth()->user();

        if (
            ($user instanceof FilamentUser) &&
            (! $user->canAccessPanel(Filament::getCurrentPanel()))
        ) {
            Filament::auth()->logout();
            $this->throwFailureValidationException();
        }

        if ($user->hasTwoFactorEnabled()) {
            $this->challengedUserId = (string) $user->getKey();
            $this->challengedRemember = $remember;
            $this->data = [];

            // CRITICAL: Filament caches the form schema for the duration of
            // the current request, and that cache was populated with the
            // email/password schema BEFORE this method ran (during property
            // hydration). Without invalidating it the same-request re-render
            // shows email + password again — and the next submit feeds those
            // values into completeTwoFactorChallenge() which then fails as
            // "invalid TOTP". Flip $hasCachedForms back to false so the next
            // $this->form access calls cacheForms() and rebuilds from
            // getForms() with the 2FA schema (the $cachedForms array stays
            // a non-null array, so the infolist resolver fallback path is
            // never taken).
            $this->hasCachedForms = false;
            $this->cachedForms = [];
            $this->form->fill();

            // once() left the user set on the guard for this request. Wipe it
            // so the admin is not treated as authenticated until they finish
            // the TOTP / recovery-code step.
            Filament::auth()->logout();

            return null;
        }

        Filament::auth()->login($user, $remember);
        session()->regenerate();

        return app(LoginResponse::class);
    }

    private function completeTwoFactorChallenge(): ?LoginResponse
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        $data = $this->form->getState();
        $code = (string) ($data['two_factor_code'] ?? '');

        /** @var User|null $user */
        $user = User::query()->find($this->challengedUserId);

        if ($user === null || ! $user->hasTwoFactorEnabled()) {
            $this->resetChallenge();
            $this->throwFailureValidationException();
        }

        $service = app(TwoFactorService::class);

        $valid = $this->useRecoveryCode
            ? $service->consumeRecoveryCode($user, $code)
            : $service->verifyTotp((string) $user->two_factor_secret, $code);

        if (! $valid) {
            throw ValidationException::withMessages([
                'data.two_factor_code' => $this->useRecoveryCode
                    ? 'That recovery code is invalid or already used.'
                    : 'That 6-digit code is invalid or expired.',
            ]);
        }

        Filament::auth()->login($user, $this->challengedRemember);
        session()->regenerate();
        $this->resetChallenge();

        return app(LoginResponse::class);
    }

    private function resetChallenge(): void
    {
        $this->challengedUserId = null;
        $this->challengedRemember = false;
        $this->useRecoveryCode = false;
    }

    /**
     * @return array<int | string, string | Form>
     */
    protected function getForms(): array
    {
        if ($this->challengedUserId !== null) {
            return [
                'form' => $this->form(
                    $this->makeForm()
                        ->schema([$this->getTwoFactorCodeFormComponent(), $this->getRecoveryToggleFormComponent()])
                        ->statePath('data'),
                ),
            ];
        }

        return parent::getForms();
    }

    protected function getTwoFactorCodeFormComponent(): Component
    {
        return TextInput::make('two_factor_code')
            ->label($this->useRecoveryCode ? 'Recovery code' : 'Authenticator code')
            ->required()
            ->autofocus()
            ->autocomplete('off')
            ->extraInputAttributes(['tabindex' => 1])
            ->when(
                ! $this->useRecoveryCode,
                fn (TextInput $input) => $input->numeric()->length(6),
            );
    }

    protected function getRecoveryToggleFormComponent(): Component
    {
        return Toggle::make('use_recovery_code')
            ->label('Use a recovery code instead')
            ->live()
            ->afterStateUpdated(function ($state): void {
                $this->useRecoveryCode = (bool) $state;
                $this->data['two_factor_code'] = null;
            });
    }

    public function getHeading(): \Illuminate\Contracts\Support\Htmlable|string
    {
        if ($this->challengedUserId !== null) {
            return 'Two-factor authentication';
        }

        return parent::getHeading();
    }
}
