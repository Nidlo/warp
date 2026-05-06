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
 * QA-AD-AUTH-004 / QA-AD-AUTH-010 — Self-service TOTP enrollment + recovery
 * code generation. Recovery codes are rendered ONCE after a successful
 * verification (security best practice — only the user has them; the server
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
            ->body('Re-enroll by scanning the QR code below.')
            ->warning()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('disable_two_factor')
                ->label('Disable 2FA')
                ->icon('heroicon-o-shield-exclamation')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('Disabling 2FA will wipe your secret + recovery codes. You\'ll need to re-enroll to log back in if your role still requires it.')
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
