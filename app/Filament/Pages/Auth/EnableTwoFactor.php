<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * QA-AD-AUTH-004 / QA-AD-AUTH-010 - Self-service TOTP enrollment + recovery
 * code generation. Recovery codes are rendered ONCE after a successful
 * verification (security best practice - only the user has them; the server
 * keeps the encrypted set for verification but never re-displays).
 */
class EnableTwoFactor extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $title = 'Two-factor authentication';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'profile/2fa';

    protected static string $view = 'filament.pages.auth.enable-two-factor';

    /** @var array<string, mixed> */
    public array $data = [];

    public ?string $pendingSecret = null;

    public ?string $pendingQrCode = null;

    /** @var array<int, string>|null */
    public ?array $freshRecoveryCodes = null;

    public function mount(): void
    {
        $this->form->fill();

        if (! $this->user()->hasTwoFactorEnabled()) {
            $service = app(TwoFactorService::class);
            $this->pendingSecret = $service->generateSecret();
            $this->pendingQrCode = $service->generateQrCode($this->user(), $this->pendingSecret);
        }
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('verification_code')
                    ->label('6-digit code from your authenticator app')
                    ->required()
                    ->length(6)
                    ->numeric()
                    ->autocomplete('off'),
            ])
            ->statePath('data');
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('verify_and_enable')
                ->label('Verify and enable 2FA')
                ->color('success')
                ->visible(fn (): bool => ! $this->user()->hasTwoFactorEnabled())
                ->action('verifyAndEnable'),
        ];
    }

    public function verifyAndEnable(): void
    {
        $state = $this->form->getState();
        $code = (string) ($state['verification_code'] ?? '');

        if ($this->pendingSecret === null) {
            throw ValidationException::withMessages([
                'data.verification_code' => 'Enrollment session expired. Refresh the page and try again.',
            ]);
        }

        $service = app(TwoFactorService::class);

        if (! $service->verifyTotp($this->pendingSecret, $code)) {
            throw ValidationException::withMessages([
                'data.verification_code' => 'That code is invalid or expired. Try again with the latest code.',
            ]);
        }

        $codes = $service->generateRecoveryCodes();
        $service->enable($this->user(), $this->pendingSecret, $codes);

        $this->freshRecoveryCodes = $codes;
        $this->pendingSecret = null;
        $this->pendingQrCode = null;
        $this->form->fill();

        Notification::make()
            ->title('Two-factor authentication enabled')
            ->body('Save the 8 recovery codes shown below. They will not be displayed again.')
            ->success()
            ->send();
    }

    public function disableTwoFactor(): void
    {
        if (! $this->user()->hasTwoFactorEnabled()) {
            return;
        }

        app(TwoFactorService::class)->disable($this->user());

        $this->freshRecoveryCodes = null;
        $service = app(TwoFactorService::class);
        $this->pendingSecret = $service->generateSecret();
        $this->pendingQrCode = $service->generateQrCode($this->user(), $this->pendingSecret);

        Notification::make()
            ->title('Two-factor authentication disabled')
            ->body('You can still log in with email or SMS OTP if those are enabled.')
            ->warning()
            ->send();
    }

    /**
     * QA-AD-AUTH-004 (rev) - toggle Email OTP for this admin. Requires
     * a verified email address (so we don't try to send to an unconfirmed
     * inbox).
     */
    public function toggleEmailOtp(): void
    {
        $user = $this->user();

        if (! $user->admin_email_otp_enabled && $user->email_verified_at === null) {
            Notification::make()
                ->title('Verify your email first')
                ->body('Confirm your email address before enabling email OTP.')
                ->danger()
                ->send();

            return;
        }

        $user->forceFill(['admin_email_otp_enabled' => ! $user->admin_email_otp_enabled])->save();

        Notification::make()
            ->title($user->admin_email_otp_enabled ? 'Email OTP enabled' : 'Email OTP disabled')
            ->success()
            ->send();
    }

    /**
     * QA-AD-AUTH-004 (rev) - toggle SMS OTP for this admin. Requires
     * a verified phone number.
     */
    public function toggleSmsOtp(): void
    {
        $user = $this->user();

        if (! $user->admin_sms_otp_enabled && $user->phone_verified_at === null) {
            Notification::make()
                ->title('Verify your phone first')
                ->body('Confirm your phone number before enabling SMS OTP.')
                ->danger()
                ->send();

            return;
        }

        $user->forceFill(['admin_sms_otp_enabled' => ! $user->admin_sms_otp_enabled])->save();

        Notification::make()
            ->title($user->admin_sms_otp_enabled ? 'SMS OTP enabled' : 'SMS OTP disabled')
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('toggle_email_otp')
                ->label(fn (): string => $this->user()->admin_email_otp_enabled ? 'Disable email OTP' : 'Enable email OTP')
                ->icon('heroicon-o-envelope')
                ->color(fn (): string => $this->user()->admin_email_otp_enabled ? 'warning' : 'primary')
                ->action('toggleEmailOtp'),
            Action::make('toggle_sms_otp')
                ->label(fn (): string => $this->user()->admin_sms_otp_enabled ? 'Disable SMS OTP' : 'Enable SMS OTP')
                ->icon('heroicon-o-device-phone-mobile')
                ->color(fn (): string => $this->user()->admin_sms_otp_enabled ? 'warning' : 'primary')
                ->action('toggleSmsOtp'),
            Action::make('disable_two_factor')
                ->label('Disable authenticator (2FA)')
                ->icon('heroicon-o-shield-exclamation')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('Disables your authenticator app + wipes recovery codes. Email / SMS OTP (if enabled) keep working.')
                ->visible(fn (): bool => $this->user()->hasTwoFactorEnabled())
                ->action('disableTwoFactor'),
        ];
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
