<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Enums\AdminVerificationMethod;
use App\Models\User;
use App\Services\Auth\AdminVerificationService;
use App\Services\Auth\TwoFactorService;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Pages\Auth\Login;
use Illuminate\Validation\ValidationException;

/**
 * QA-AD-AUTH-004 (rev) - Soft three-method admin second-factor cascade.
 * After password validates, picks the highest-priority enabled method
 * (TOTP > Email > SMS) and prompts for it. Admins with no method
 * enabled log in straight through; a soft banner nudges them to add
 * one but never blocks the panel.
 *
 * Fallback: on the prompt screen, the admin can switch to any OTHER
 * enabled method via a link (covers the "I lost my phone" case when
 * they had multiple methods enabled), or punch in a recovery code.
 *
 * Internal state when challenged:
 *   $challengedUserId    - the user we validated password for
 *   $challengedRemember  - whether they ticked "remember me"
 *   $activeMethod        - one of 'totp', 'email', 'sms', 'recovery'
 */
class TwoFactorAwareLogin extends Login
{
    public ?string $challengedUserId = null;

    public bool $challengedRemember = false;

    public ?string $activeMethod = null;

    public function authenticate(): ?LoginResponse
    {
        if ($this->challengedUserId !== null) {
            return $this->completeChallenge();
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
        // on the admin's second-factor preference before deciding whether to
        // log them in for real.
        if (! Filament::auth()->once($credentials)) {
            $this->throwFailureValidationException();
        }

        /** @var User $user */
        $user = Filament::auth()->user();

        if (
            ($user instanceof FilamentUser)
            && (! $user->canAccessPanel(Filament::getCurrentPanel()))
        ) {
            Filament::auth()->logout();
            $this->throwFailureValidationException();
        }

        $defaultMethod = app(AdminVerificationService::class)->defaultMethodFor($user);

        if ($defaultMethod === null) {
            // No second factor configured. Log in directly - the
            // soft banner in the panel will nudge them to set one up.
            Filament::auth()->login($user, $remember);
            session()->regenerate();
            session()->put(
                'password_hash_'.config('auth.defaults.guard'),
                $user->getAuthPassword(),
            );

            return app(LoginResponse::class);
        }

        $this->challengedUserId = (string) $user->getKey();
        $this->challengedRemember = $remember;
        $this->activeMethod = $defaultMethod->value;
        $this->data = [];

        // For email / SMS, dispatch the code now. TOTP doesn't need an
        // out-of-band send - the authenticator already has the secret.
        if ($defaultMethod !== AdminVerificationMethod::Totp) {
            app(AdminVerificationService::class)->sendCode($user, $defaultMethod);
            $this->codeSentNotification($defaultMethod);
        }

        $this->rebuildFormForChallenge();

        // Wipe the once() user - the admin is NOT authenticated until they
        // finish the second-factor step.
        Filament::auth()->logout();

        return null;
    }

    private function completeChallenge(): ?LoginResponse
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        $data = $this->form->getState();
        $code = (string) ($data['verification_code'] ?? '');

        /** @var User|null $user */
        $user = User::query()->find($this->challengedUserId);
        if ($user === null) {
            $this->resetChallenge();
            $this->throwFailureValidationException();
        }

        $valid = $this->verifyCurrentMethod($user, $code);
        if (! $valid) {
            throw ValidationException::withMessages([
                'data.verification_code' => $this->invalidCodeMessage(),
            ]);
        }

        Filament::auth()->login($user, $this->challengedRemember);
        session()->regenerate();
        // CRITICAL - keep AuthenticateSession happy across the impersonation
        // flow added in sprint 16. Without this re-stamp, the password_hash
        // session entry stays as whatever the previous user had and the next
        // request triggers a 419 page-expired.
        session()->put(
            'password_hash_'.config('auth.defaults.guard'),
            $user->getAuthPassword(),
        );
        $this->resetChallenge();

        return app(LoginResponse::class);
    }

    /**
     * Switch to another enabled second-factor method mid-challenge.
     * Validates the requested method is on for the user, then re-sends
     * (for email/sms) and re-renders the form schema.
     */
    public function switchMethod(string $method): void
    {
        $user = $this->challengedUser();
        if ($user === null) {
            return;
        }

        if ($method === 'recovery') {
            // Recovery codes are a TOTP fallback - only allowed if TOTP
            // is enabled (since the codes are minted at TOTP enrolment).
            if (! $user->hasTwoFactorEnabled()) {
                return;
            }
            $this->activeMethod = 'recovery';
            $this->data = [];
            $this->rebuildFormForChallenge();

            return;
        }

        $requested = AdminVerificationMethod::tryFrom($method);
        if ($requested === null) {
            return;
        }

        if (! in_array($requested, $user->enabledAdminVerificationMethods(), true)) {
            return;
        }

        $this->activeMethod = $requested->value;
        $this->data = [];

        if ($requested !== AdminVerificationMethod::Totp) {
            app(AdminVerificationService::class)->sendCode($user, $requested);
            $this->codeSentNotification($requested);
        }

        $this->rebuildFormForChallenge();
    }

    /**
     * Re-dispatch the email/SMS code for the active method.
     */
    public function resendCode(): void
    {
        $user = $this->challengedUser();
        $method = $this->currentMethodEnum();
        if ($user === null || $method === null || $method === AdminVerificationMethod::Totp) {
            return;
        }

        app(AdminVerificationService::class)->sendCode($user, $method);
        $this->codeSentNotification($method);
    }

    private function verifyCurrentMethod(User $user, string $code): bool
    {
        return match ($this->activeMethod) {
            'totp' => app(TwoFactorService::class)->verifyTotp(
                (string) $user->two_factor_secret,
                $code,
            ),
            'recovery' => app(TwoFactorService::class)->consumeRecoveryCode($user, $code),
            'email' => app(AdminVerificationService::class)->verifyCode(
                $user,
                AdminVerificationMethod::Email,
                $code,
            ),
            'sms' => app(AdminVerificationService::class)->verifyCode(
                $user,
                AdminVerificationMethod::Sms,
                $code,
            ),
            default => false,
        };
    }

    private function invalidCodeMessage(): string
    {
        return match ($this->activeMethod) {
            'recovery' => 'That recovery code is invalid or already used.',
            'email' => 'That email code is invalid or expired. Resend a fresh one and try again.',
            'sms' => 'That SMS code is invalid or expired. Resend a fresh one and try again.',
            default => 'That 6-digit code is invalid or expired.',
        };
    }

    private function challengedUser(): ?User
    {
        if ($this->challengedUserId === null) {
            return null;
        }

        return User::query()->find($this->challengedUserId);
    }

    private function currentMethodEnum(): ?AdminVerificationMethod
    {
        return match ($this->activeMethod) {
            'totp' => AdminVerificationMethod::Totp,
            'email' => AdminVerificationMethod::Email,
            'sms' => AdminVerificationMethod::Sms,
            default => null,
        };
    }

    private function codeSentNotification(AdminVerificationMethod $method): void
    {
        $body = match ($method) {
            AdminVerificationMethod::Email => 'Check your inbox for the 6-digit code (valid for 5 minutes).',
            AdminVerificationMethod::Sms => 'A 6-digit code was sent to your phone (valid for 5 minutes).',
            AdminVerificationMethod::Totp => 'Use your authenticator app to get the current 6-digit code.',
        };
        FilamentNotification::make()
            ->title('Code sent')
            ->body($body)
            ->success()
            ->send();
    }

    private function rebuildFormForChallenge(): void
    {
        // See sprint 14 bug history: Filament caches the form schema for
        // the current request. Without invalidating it, the same-request
        // re-render still shows email + password. Flipping $hasCachedForms
        // back to false makes the next $this->form access rebuild from
        // getForms() with the challenge schema.
        $this->hasCachedForms = false;
        $this->cachedForms = [];
        $this->form->fill();
    }

    private function resetChallenge(): void
    {
        $this->challengedUserId = null;
        $this->challengedRemember = false;
        $this->activeMethod = null;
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
                        ->schema([$this->getVerificationCodeFormComponent()])
                        ->statePath('data'),
                ),
            ];
        }

        return parent::getForms();
    }

    protected function getVerificationCodeFormComponent(): Component
    {
        $isRecovery = $this->activeMethod === 'recovery';
        $label = match ($this->activeMethod) {
            'email' => 'Email code',
            'sms' => 'SMS code',
            'recovery' => 'Recovery code',
            default => 'Authenticator code',
        };

        return TextInput::make('verification_code')
            ->label($label)
            ->required()
            ->autofocus()
            ->autocomplete('off')
            ->extraInputAttributes(['tabindex' => 1])
            ->when(
                ! $isRecovery,
                fn (TextInput $input) => $input->numeric()->length(6),
            );
    }

    /**
     * @return array<\Filament\Actions\Action | \Filament\Actions\ActionGroup>
     */
    protected function getFormActions(): array
    {
        if ($this->challengedUserId === null) {
            return parent::getFormActions();
        }

        $actions = [
            Action::make('verify')
                ->label('Verify and sign in')
                ->submit('authenticate'),
        ];

        $user = $this->challengedUser();
        if ($user === null) {
            return $actions;
        }

        // Resend (email + sms only).
        if (in_array($this->activeMethod, ['email', 'sms'], true)) {
            $actions[] = Action::make('resend')
                ->label('Resend code')
                ->link()
                ->action('resendCode');
        }

        // Fallback links - only show methods the user has enabled AND that
        // aren't the one we're currently prompting for.
        $enabled = $user->enabledAdminVerificationMethods();
        foreach ($enabled as $method) {
            if ($method->value === $this->activeMethod) {
                continue;
            }
            $actions[] = Action::make('switch_'.$method->value)
                ->label('Use '.strtolower($method->label()).' instead')
                ->link()
                ->action(fn () => $this->switchMethod($method->value));
        }

        // Recovery-code link - only when TOTP is enabled and we're not
        // already in recovery mode.
        if ($user->hasTwoFactorEnabled() && $this->activeMethod !== 'recovery') {
            $actions[] = Action::make('switch_recovery')
                ->label('Use a recovery code instead')
                ->link()
                ->action(fn () => $this->switchMethod('recovery'));
        }

        return $actions;
    }

    public function getHeading(): \Illuminate\Contracts\Support\Htmlable|string
    {
        if ($this->challengedUserId !== null) {
            return match ($this->activeMethod) {
                'email' => 'Enter your email code',
                'sms' => 'Enter your SMS code',
                'recovery' => 'Use a recovery code',
                default => 'Two-factor authentication',
            };
        }

        return parent::getHeading();
    }
}
